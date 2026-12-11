<?php
declare(strict_types=1);

/**
 * B3-S 管理员撤销 HTTP 验收（ms_test + Redis DB 15）。
 * 每个成功撤销会 trip；按 T04 通过 CLI 冷却后释放，再执行下一用例。
 */

require dirname(__DIR__) . '/vendor/autoload.php';

$base = rtrim($argv[1] ?? 'http://127.0.0.1:8000', '/');
$pdo = new PDO('mysql:host=127.0.0.1;dbname=ms_test;charset=utf8mb4', 'root', 'root', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== 'ms_test') {
    fwrite(STDERR, "ABORT: 数据库不是 ms_test\n");
    exit(2);
}

$think = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/think') . ' auth:audit-recover';
$pass = 0; $fail = 0;
function check(string $n, bool $ok, string $x = ''): void { global $pass,$fail; echo ($ok?'[PASS] ':'[FAIL] '),$n,($x!==''?" ($x)":''),PHP_EOL; $ok?$pass++:$fail++; }
function http(string $m, string $u, array $h = [], ?array $b = null): array {
    $ch = curl_init($u); $headers = array_merge($h, ['Connection: close']);
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST=>$m, CURLOPT_RETURNTRANSFER=>true, CURLOPT_TIMEOUT=>20,
        CURLOPT_HTTP_VERSION=>CURL_HTTP_VERSION_1_0, CURLOPT_HTTPHEADER=>$headers]);
    if ($b !== null) { curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($b)); }
    $raw=(string)curl_exec($ch); $code=(int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch);
    $j=json_decode($raw,true); return ['http'=>$code,'json'=>is_array($j)?$j:null];
}
function login(string $base,string $u,string $p): string { $r=http('POST',$base.'/api/v1/auth/login',['Content-Type: application/json'],['username'=>$u,'password'=>$p]); return (string)($r['json']['data']['access_token'] ?? ''); }

$pw='Qa-B3S-Pass-2026!'; $tag=bin2hex(random_bytes(4));
$admin='b3s_admin_'.$tag; $super='b3s_super_'.$tag; $noPerm='b3s_noperm_'.$tag; $target='b3s_target_'.$tag;
$roleAdmin='b3s_roleadmin_'.$tag; $roleNo='b3s_roleno_'.$tag;

// 启动前状态清理：pending 必须为 0（先尝试恢复），tripped 则冷却后由 CLI 释放
$pdo->exec("UPDATE auth_runtime_state SET tripped_at='" . gmdate('Y-m-d H:i:s', time() - 120) . "' WHERE id=1");
exec($think . ' 2>&1');
$left = (int)$pdo->query('SELECT COUNT(*) FROM auth_pending_op')->fetchColumn();
if ($left > 0) { fwrite(STDERR, "ABORT: 存在无法清理的 pending={$left}，请人工核实\n"); exit(2); }
if ((string)$pdo->query('SELECT state FROM auth_runtime_state WHERE id=1')->fetchColumn() !== 'healthy') {
    fwrite(STDERR, "ABORT: 熔断未能通过 CLI 释放\n"); exit(2);
}

function release(string $think, PDO $pdo): bool {
    $pdo->exec("UPDATE auth_runtime_state SET tripped_at='" . gmdate('Y-m-d H:i:s', time() - 120) . "' WHERE id=1");
    exec($think . ' 2>&1');
    return (int)$pdo->query('SELECT COUNT(*) FROM auth_pending_op')->fetchColumn() === 0
        && (string)$pdo->query('SELECT state FROM auth_runtime_state WHERE id=1')->fetchColumn() === 'healthy';
}

try {
    $ph=password_hash($pw,PASSWORD_ARGON2ID);

    $permCode='sys.session.revoke';
    if ((int)$pdo->query("SELECT id FROM sys_permission WHERE code='{$permCode}'")->fetchColumn() === 0) {
        $pdo->prepare('INSERT INTO sys_permission (code,name,module,is_deprecated) VALUES (?,?,?,0)')->execute([$permCode,'强制下线他人会话','sys']);
    }
    $permId=(int)$pdo->query("SELECT id FROM sys_permission WHERE code='{$permCode}'")->fetchColumn();

    $pdo->prepare('INSERT INTO sys_role (code,name,is_super,status) VALUES (?,?,0,1)')->execute([$roleAdmin,$roleAdmin]);
    $ridAdmin=(int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO sys_role_permission (role_id,permission_id) VALUES (?,?)')->execute([$ridAdmin,$permId]);
    $pdo->prepare('INSERT INTO sys_role (code,name,is_super,status) VALUES (?,?,0,1)')->execute([$roleNo,$roleNo]);
    $ridNo=(int)$pdo->lastInsertId();

    $ridSuper=(int)$pdo->query('SELECT id FROM sys_role WHERE is_super=1 LIMIT 1')->fetchColumn();
    if ($ridSuper === 0) {
        $pdo->prepare('INSERT INTO sys_role (code,name,is_super,status) VALUES (?,?,1,1)')->execute(['b3s_superrole_'.$tag,'b3s_superrole_'.$tag]);
        $ridSuper=(int)$pdo->lastInsertId();
    }

    foreach ([$admin,$super,$noPerm,$target] as $u) {
        $pdo->prepare('INSERT INTO sys_user (username,password_hash,nickname,status,must_change_password) VALUES (?,?,?,1,0)')->execute([$u,$ph,$u]);
    }
    $aid=(int)$pdo->query("SELECT id FROM sys_user WHERE username='{$admin}'")->fetchColumn();
    $sidActor=(int)$pdo->query("SELECT id FROM sys_user WHERE username='{$super}'")->fetchColumn();
    $nid=(int)$pdo->query("SELECT id FROM sys_user WHERE username='{$noPerm}'")->fetchColumn();
    $tid=(int)$pdo->query("SELECT id FROM sys_user WHERE username='{$target}'")->fetchColumn();
    $pdo->prepare('INSERT INTO sys_user_role (user_id,role_id) VALUES (?,?)')->execute([$aid,$ridAdmin]);
    $pdo->prepare('INSERT INTO sys_user_role (user_id,role_id) VALUES (?,?)')->execute([$sidActor,$ridSuper]);
    $pdo->prepare('INSERT INTO sys_user_role (user_id,role_id) VALUES (?,?)')->execute([$nid,$ridNo]);

    $mkSession=function(int $uid,string $seed) use ($pdo): string {
        $sid=\app\auth\Support\Random::ulid(); $now=gmdate('Y-m-d H:i:s');
        $pdo->prepare('INSERT INTO auth_session (id,user_id,current_token_hash,last_seen_at,absolute_expires_at,status,login_ip,user_agent,device_label,created_at,updated_at) VALUES (?,?,?,?,?,\'active\',\'127.0.0.1\',\'smoke\',\'\',?,?)')
            ->execute([$sid,$uid,hash('sha256',$seed.'-'.$sid),$now,gmdate('Y-m-d H:i:s',time()+3600),$now,$now]);
        return $sid;
    };

    // 1/2 登录（普通管理员 / 超管，独立身份）
    $tokenAdmin=login($base,$admin,$pw); $tokenSuper=login($base,$super,$pw);
    check('1 普通管理员登录', $tokenAdmin!=='');
    check('2 超级管理员登录', $tokenSuper!=='' && $tokenSuper!==$tokenAdmin);

    // 3/4/5/6 active 撤销
    $s1=$mkSession($tid,'s1');
    $r=http('DELETE',$base."/api/v1/auth/users/{$tid}/sessions/{$s1}",['Authorization: Bearer '.$tokenAdmin]);
    check('3 普通管理员撤销 active = 200', $r['http']===200, 'http='.$r['http']);
    $row=$pdo->prepare('SELECT * FROM auth_session WHERE id=?'); $row->execute([$s1]); $row=$row->fetch(PDO::FETCH_ASSOC);
    check('4 Session 状态/admin_revoked/ended_at', $row['status']==='revoked' && $row['end_reason']==='admin_revoked' && !empty($row['ended_at']));

    $audit=$pdo->prepare("SELECT * FROM auth_audit_log WHERE event_type='session_revoked' AND target_id=?");
    $audit->execute([$s1]); $a=$audit->fetch(PDO::FETCH_ASSOC) ?: [];
    $meta=json_decode((string)($a['meta']??''),true);
    $opOk = isset($a['operation_id']) && preg_match('/^[0-9a-f]{64}$/',(string)$a['operation_id'])===1;
    check('5 审计字段与 meta', (string)($a['actor_user_id']??'')===(string)$aid && (string)($a['target_id']??'')===$s1
        && (string)($a['request_id']??'')!=='' && $opOk && ($meta['reason']??'')==='admin_revoked');
    $p1=(int)$pdo->query("SELECT COUNT(*) FROM auth_pending_op WHERE operation_id='".($a['operation_id']??'')."'")->fetchColumn();
    check('6 在线事务成功后 pending 已删除', $p1===0);
    check('7 CLI 冷却后释放', release($think,$pdo));

    // 8 超管撤销另一会话
    $s2=$mkSession($tid,'s2');
    $r=http('DELETE',$base."/api/v1/auth/users/{$tid}/sessions/{$s2}",['Authorization: Bearer '.$tokenSuper]);
    check('8 超管撤销 = 200', $r['http']===200, 'http='.$r['http']);
    release($think,$pdo);

    // 9/10 已终止再撤销
    $r=http('DELETE',$base."/api/v1/auth/users/{$tid}/sessions/{$s1}",['Authorization: Bearer '.$tokenAdmin]);
    check('9 已终止 = 200', $r['http']===200, 'http='.$r['http']);
    $audit->execute([$s1]); $rows=$audit->fetchAll(PDO::FETCH_ASSOC);
    $last=end($rows); $m2=json_decode((string)($last['meta']??''),true);
    check('10 already_terminated + from_reason', ($m2['reason']??'')==='already_terminated' && ($m2['from_reason']??'')==='admin_revoked');
    release($think,$pdo);

    // 11/12 无 Token / 无权限
    $r=http('DELETE',$base."/api/v1/auth/users/{$tid}/sessions/{$s1}");
    check('11 无 Token = 401', $r['http']===401, 'http='.$r['http']);
    $tokenNo=login($base,$noPerm,$pw);
    $r=http('DELETE',$base."/api/v1/auth/users/{$tid}/sessions/{$s1}",['Authorization: Bearer '.$tokenNo]);
    $denied=(int)$pdo->query("SELECT COUNT(*) FROM auth_audit_log WHERE event_type='permission_denied'")->fetchColumn();
    check('12 无权限 = 403 + permission_denied', $r['http']===403 && $denied>0, 'http='.$r['http']);

    // 13/14/15 不存在与归属不一致
    $r=http('DELETE',$base."/api/v1/auth/users/999999/sessions/{$s1}",['Authorization: Bearer '.$tokenAdmin]);
    check('13 uid 不存在 = 404', $r['http']===404, 'http='.$r['http']);
    $r=http('DELETE',$base."/api/v1/auth/users/{$tid}/sessions/01JABCDEFGHJKMNPQRSTVWXYZ0",['Authorization: Bearer '.$tokenAdmin]);
    check('14 sid 不存在 = 404', $r['http']===404, 'http='.$r['http']);
    $foreign=$mkSession($nid,'foreign');
    $before=(int)$pdo->query('SELECT COUNT(*) FROM auth_pending_op')->fetchColumn();
    $r=http('DELETE',$base."/api/v1/auth/users/{$tid}/sessions/{$foreign}",['Authorization: Bearer '.$tokenAdmin]);
    $after=(int)$pdo->query('SELECT COUNT(*) FROM auth_pending_op')->fetchColumn();
    check('15 归属不一致 = 404 且不登记 pending', $r['http']===404 && $after===$before, 'http='.$r['http']);

    // 16 审计失败 → 503 → 恢复
    $s3=$mkSession($tid,'s3');
    $pdo->exec("CREATE TRIGGER trg_b3s_http BEFORE INSERT ON auth_audit_log FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='injected'");
    try {
        $r=http('DELETE',$base."/api/v1/auth/users/{$tid}/sessions/{$s3}",['Authorization: Bearer '.$tokenAdmin]);
        $st3=(string)$pdo->query("SELECT status FROM auth_session WHERE id='{$s3}'")->fetchColumn();
        $pend3=(int)$pdo->query("SELECT COUNT(*) FROM auth_pending_op WHERE session_id='{$s3}'")->fetchColumn();
        $state3=(string)$pdo->query('SELECT state FROM auth_runtime_state WHERE id=1')->fetchColumn();
    } finally {
        $pdo->exec('DROP TRIGGER IF EXISTS trg_b3s_http');
    }
    check('16a 审计失败 = 503 + 回滚 + pending', $r['http']===503 && $st3==='active' && $pend3===1 && $state3==='tripped',
        'http='.$r['http'].' pending='.$pend3);
    release($think,$pdo);
    $st3=(string)$pdo->query("SELECT status FROM auth_session WHERE id='{$s3}'")->fetchColumn();
    $aud=(int)$pdo->query("SELECT COUNT(*) FROM auth_audit_log WHERE event_type='session_revoked' AND target_id='{$s3}'")->fetchColumn();
    check('16b CLI 恢复成功并释放', $st3==='revoked' && $aud===1 && (int)$pdo->query('SELECT COUNT(*) FROM auth_pending_op')->fetchColumn()===0
        && (string)$pdo->query('SELECT state FROM auth_runtime_state WHERE id=1')->fetchColumn()==='healthy');
} finally {
    // 先通过 CLI 恢复；未恢复则保留测试数据用于诊断，禁止删 pending 伪造成功
    try { exec($think . ' 2>&1'); } catch (\Throwable $ignored) {}
    $pendingLeft = (int) $pdo->query('SELECT COUNT(*) FROM auth_pending_op')->fetchColumn();
    $stateLeft = (string) $pdo->query('SELECT state FROM auth_runtime_state WHERE id=1')->fetchColumn();
    if ($pendingLeft === 0 && $stateLeft === 'healthy') {
        $pdo->exec("DELETE FROM auth_pending_op WHERE session_id IN (SELECT id FROM auth_session WHERE user_id IN (SELECT id FROM sys_user WHERE username LIKE 'b3s\\_%_{$tag}'))");
        $pdo->exec("DELETE FROM auth_session WHERE user_id IN (SELECT id FROM sys_user WHERE username LIKE 'b3s\\_%_{$tag}')");
        $pdo->exec("DELETE FROM sys_user_role WHERE user_id IN (SELECT id FROM sys_user WHERE username LIKE 'b3s\\_%_{$tag}')");
        $pdo->exec("DELETE FROM sys_user WHERE username LIKE 'b3s\\_%_{$tag}'");
        $pdo->exec("DELETE FROM sys_role WHERE code LIKE 'b3s\\_%_{$tag}'");
    } else {
        fwrite(STDERR, "WARN: 恢复未完成（pending={$pendingLeft}, state={$stateLeft}），保留测试数据用于诊断\n");
    }
    $pdo->exec('DROP TRIGGER IF EXISTS trg_b3s_http');
}

echo "\n结果：{$pass} 通过 / {$fail} 失败\n";
exit($fail===0?0:1);
