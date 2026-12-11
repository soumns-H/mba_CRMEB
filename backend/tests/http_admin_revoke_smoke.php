<?php
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

/** B3-S 管理员撤销 HTTP 冒烟（ms_test + Redis DB 15）。 */

$base = rtrim($argv[1] ?? 'http://127.0.0.1:8000', '/');
$pdo = new PDO('mysql:host=127.0.0.1;dbname=ms_test;charset=utf8mb4', 'root', 'root', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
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
$actor='b3s_admin_'.$tag; $noPerm='b3s_noperm_'.$tag; $target='b3s_target_'.$tag;
$roleSuper='b3s_super_'.$tag; $roleNo='b3s_norole_'.$tag;

try {
    $ph=password_hash($pw,PASSWORD_ARGON2ID);

    $permCode = 'sys.session.revoke';
    if ((int) $pdo->query("SELECT id FROM sys_permission WHERE code='{$permCode}'")->fetchColumn() === 0) {
        $pdo->prepare('INSERT INTO sys_permission (code,name,module,is_deprecated) VALUES (?,?,?,0)')
            ->execute([$permCode, '强制下线他人会话', 'sys']);
    }

    // 复用已有超管角色（uk_super 约束：全局只允许一个 is_super=1）
    $ridSuper = (int) $pdo->query('SELECT id FROM sys_role WHERE is_super=1 LIMIT 1')->fetchColumn();
    if ($ridSuper === 0) {
        $pdo->prepare('INSERT INTO sys_role (code,name,is_super,status) VALUES (?,?,1,1)')->execute([$roleSuper, $roleSuper]);
        $ridSuper = (int) $pdo->lastInsertId();
    }
    $pdo->prepare('INSERT INTO sys_role (code,name,is_super,status) VALUES (?,?,0,1)')->execute([$roleNo, $roleNo]);
    $ridNo = (int) $pdo->query("SELECT id FROM sys_role WHERE code='{$roleNo}'")->fetchColumn();

    foreach ([$actor,$noPerm,$target] as $u) {
        $pdo->prepare('INSERT INTO sys_user (username,password_hash,nickname,status,must_change_password) VALUES (?,?,?,1,0)')->execute([$u,$ph,$u]);
    }
    $aid=(int)$pdo->query("SELECT id FROM sys_user WHERE username='{$actor}'")->fetchColumn();
    $nid=(int)$pdo->query("SELECT id FROM sys_user WHERE username='{$noPerm}'")->fetchColumn();
    $tid=(int)$pdo->query("SELECT id FROM sys_user WHERE username='{$target}'")->fetchColumn();
    $pdo->prepare('INSERT INTO sys_user_role (user_id,role_id) VALUES (?,?)')->execute([$aid,$ridSuper]);
    $pdo->prepare('INSERT INTO sys_user_role (user_id,role_id) VALUES (?,?)')->execute([$nid,$ridNo]);

    $sid=\app\auth\Support\Random::ulid();
    $now=gmdate('Y-m-d H:i:s');
    $pdo->prepare('INSERT INTO auth_session (id,user_id,current_token_hash,last_seen_at,absolute_expires_at,status,login_ip,user_agent,device_label,created_at,updated_at) VALUES (?,?,?,?,?,\'active\',\'127.0.0.1\',\'smoke\',\'\',?,?)')
        ->execute([$sid,$tid,hash('sha256','smoke-s-'.$tag),$now,gmdate('Y-m-d H:i:s',time()+3600),$now,$now]);

    $token=login($base,$actor,$pw); $tokenNo=login($base,$noPerm,$pw);
    check('login actor', $token!==''); check('login no-perm', $tokenNo!=='');

    // 有权限撤销
    $r=http('DELETE',$base."/api/v1/auth/users/{$tid}/sessions/{$sid}",['Authorization: Bearer '.$token]);
    $st=(string)$pdo->query("SELECT status FROM auth_session WHERE id='{$sid}'")->fetchColumn();
    $audit=(int)$pdo->query("SELECT COUNT(*) FROM auth_audit_log WHERE event_type='session_revoked' AND target_id='{$sid}'")->fetchColumn();
    check('admin revoke active', $r['http']===200 && $st==='revoked' && $audit===1, 'http='.$r['http'].' status='.$st.' audit='.$audit);

    // 在线撤销会先 trip；按 T04 由 CLI 在冷却后释放（测试里把冷却时间提前）
    $pdo->exec("UPDATE auth_runtime_state SET tripped_at='" . gmdate('Y-m-d H:i:s', time() - 120) . "' WHERE id=1");
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/think') . ' auth:audit-recover 2>&1');
    check('breaker released after recover', (string)$pdo->query('SELECT state FROM auth_runtime_state WHERE id=1')->fetchColumn() === 'healthy');

    // 已终止 → 200 幂等
    $r=http('DELETE',$base."/api/v1/auth/users/{$tid}/sessions/{$sid}",['Authorization: Bearer '.$token]);
    check('admin revoke terminated', $r['http']===200, 'http='.$r['http']);

    // 无 Token 401
    $r=http('DELETE',$base."/api/v1/auth/users/{$tid}/sessions/{$sid}");
    check('no token', $r['http']===401, 'http='.$r['http']);

    // 无权限 403 + permission_denied
    $r=http('DELETE',$base."/api/v1/auth/users/{$tid}/sessions/{$sid}",['Authorization: Bearer '.$tokenNo]);
    $denied=(int)$pdo->query("SELECT COUNT(*) FROM auth_audit_log WHERE event_type='permission_denied'")->fetchColumn();
    check('no permission', $r['http']===403 && $denied>0, 'http='.$r['http']);

    // 不存在 uid / sid / 归属不一致 404
    $r=http('DELETE',$base."/api/v1/auth/users/999999/sessions/{$sid}",['Authorization: Bearer '.$token]);
    check('uid not found', $r['http']===404, 'http='.$r['http']);
    $r=http('DELETE',$base."/api/v1/auth/users/{$tid}/sessions/01JABCDEFGHJKMNPQRSTVWXYZ0",['Authorization: Bearer '.$token]);
    check('sid not found', $r['http']===404, 'http='.$r['http']);

    // 审计失败注入
    $sid2=\app\auth\Support\Random::ulid();
    $pdo->prepare('INSERT INTO auth_session (id,user_id,current_token_hash,last_seen_at,absolute_expires_at,status,login_ip,user_agent,device_label,created_at,updated_at) VALUES (?,?,?,?,?,\'active\',\'127.0.0.1\',\'smoke\',\'\',?,?)')
        ->execute([$sid2,$tid,hash('sha256','smoke-t-'.$tag),$now,gmdate('Y-m-d H:i:s',time()+3600),$now,$now]);
    $pdo->exec("CREATE TRIGGER trg_b3s_http BEFORE INSERT ON auth_audit_log FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='injected'");
    try {
        $r=http('DELETE',$base."/api/v1/auth/users/{$tid}/sessions/{$sid2}",['Authorization: Bearer '.$token]);
        $st2=(string)$pdo->query("SELECT status FROM auth_session WHERE id='{$sid2}'")->fetchColumn();
        $pend=(int)$pdo->query("SELECT COUNT(*) FROM auth_pending_op WHERE session_id='{$sid2}'")->fetchColumn();
        $state=(string)$pdo->query('SELECT state FROM auth_runtime_state WHERE id=1')->fetchColumn();
        check('audit failure 503 + rollback', $r['http']===503 && $st2==='active' && $pend===1 && $state==='tripped', 'http='.$r['http'].' pending='.$pend);
    } finally {
        $pdo->exec('DROP TRIGGER IF EXISTS trg_b3s_http');
    }
} finally {
    $pdo->exec("DELETE FROM auth_pending_op WHERE session_id IN (SELECT id FROM auth_session WHERE user_id IN (SELECT id FROM sys_user WHERE username LIKE 'b3s\\_%_{$tag}'))");
    $pdo->exec("DELETE FROM auth_session WHERE user_id IN (SELECT id FROM sys_user WHERE username LIKE 'b3s\\_%_{$tag}')");
    $pdo->exec("DELETE FROM sys_user_role WHERE user_id IN (SELECT id FROM sys_user WHERE username LIKE 'b3s\\_%_{$tag}')");
    $pdo->exec("DELETE FROM sys_user WHERE username LIKE 'b3s\\_%_{$tag}'");
    $pdo->exec("DELETE FROM sys_role WHERE code LIKE 'b3s\\_%_{$tag}'");
    $pdo->exec('DROP TRIGGER IF EXISTS trg_b3s_http');
}

echo "\n结果：{$pass} 通过 / {$fail} 失败\n";
exit($fail===0?0:1);
