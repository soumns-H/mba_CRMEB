<?php
declare(strict_types=1);

/**
 * 批次 1 只读结构校验：比对 information_schema 与 T03/T04 冻结设计。
 * 用法：php database/verify/schema_check.php
 * 退出码：0 全部通过；1 存在差异。
 */

$envFile = dirname(__DIR__, 2) . '/.env';
$env = [];
foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
    $line = trim($line);
    if ($line === '' || str_starts_with($line, '#')) {
        continue;
    }
    if (str_contains($line, '=')) {
        [$k, $v] = explode('=', $line, 2);
        $env[trim($k)] = trim($v, " \t\"'");
    }
}

$dsn = sprintf(
    'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
    $env['DB_HOST'] ?? '127.0.0.1',
    $env['DB_PORT'] ?? '3306',
    $env['DB_NAME'] ?? 'management_system'
);

try {
    $pdo = new PDO($dsn, $env['DB_USER'] ?? 'root', $env['DB_PASS'] ?? '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
} catch (Throwable $e) {
    fwrite(STDERR, "[FAIL] 无法连接数据库：{$e->getMessage()}\n");
    exit(1);
}

$db = $env['DB_NAME'] ?? 'management_system';

/** @var array<string, array{cols:int, pk:array<string>, uk:array<string>, idx:array<string>}> */
$expect = [
    'sys_user'            => ['cols' => 11, 'pk' => ['id'], 'uk' => ['uk_username'], 'idx' => ['idx_status']],
    'sys_role'            => ['cols' => 10, 'pk' => ['id'], 'uk' => ['uk_code', 'uk_super'], 'idx' => ['idx_status']],
    'sys_permission'      => ['cols' => 7,  'pk' => ['id'], 'uk' => ['uk_code'], 'idx' => ['idx_module', 'idx_deprecated']],
    'sys_menu'            => ['cols' => 13, 'pk' => ['id'], 'uk' => ['uk_path'], 'idx' => ['idx_parent', 'idx_status']],
    'sys_user_role'       => ['cols' => 3,  'pk' => ['user_id', 'role_id'], 'uk' => [], 'idx' => ['idx_role']],
    'sys_role_permission' => ['cols' => 3,  'pk' => ['role_id', 'permission_id'], 'uk' => [], 'idx' => ['idx_permission']],
    'sys_role_menu'       => ['cols' => 3,  'pk' => ['role_id', 'menu_id'], 'uk' => [], 'idx' => ['idx_menu']],
    'auth_session'        => ['cols' => 16, 'pk' => ['id'], 'uk' => ['uk_current_token', 'uk_prev_token'],
                              'idx' => ['idx_user_status', 'idx_user_seen', 'idx_absolute_expires']],
    'auth_audit_log'      => ['cols' => 12, 'pk' => ['id'], 'uk' => ['uk_operation'],
                              'idx' => ['idx_event_created', 'idx_actor_created', 'idx_request', 'idx_created_at']],
    'auth_runtime_state'  => ['cols' => 5,  'pk' => ['id'], 'uk' => [], 'idx' => []],
    'auth_pending_op'     => ['cols' => 14, 'pk' => ['operation_id'], 'uk' => [],
                              'idx' => ['idx_created', 'idx_session']],
];

/** 需要 ascii/ascii_bin 的列 */
$asciiCols = [
    'auth_session'   => ['id', 'current_token_hash', 'prev_token_hash'],
    'auth_audit_log' => ['request_id', 'operation_id'],
    'auth_pending_op' => ['operation_id', 'request_id'],
];

$fails = [];
$checks = 0;

$pass = function (string $msg) {
    echo "  [PASS] {$msg}\n";
};
$fail = function (string $msg) use (&$fails) {
    echo "  [FAIL] {$msg}\n";
    $fails[] = $msg;
};

$tables = $pdo->query('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = ' . $pdo->quote($db) . ' AND TABLE_TYPE = \'BASE TABLE\'')
    ->fetchAll(PDO::FETCH_COLUMN);

// V1 表数量（含 migrations）
$checks++;
$expectedTables = array_keys($expect);
$missing = array_diff($expectedTables, $tables);
$extra = array_diff($tables, array_merge($expectedTables, ['migrations']));
if ($missing || $extra) {
    $fail('V1 表集合不匹配 missing=' . implode(',', $missing) . ' extra=' . implode(',', $extra));
} else {
    $pass('V1 11 张业务表齐全（另有 migrations）');
}

$totalCols = 0;
foreach ($expect as $table => $spec) {
    if ($missing && in_array($table, $missing, true)) {
        continue;
    }
    // V2 字段数
    $checks++;
    $cols = $pdo->prepare('SELECT COLUMN_NAME, IS_NULLABLE, COLUMN_DEFAULT, COLUMN_TYPE, CHARACTER_SET_NAME, COLLATION_NAME, COLUMN_COMMENT, EXTRA
                           FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION');
    $cols->execute([$db, $table]);
    $rows = $cols->fetchAll(PDO::FETCH_ASSOC);
    $totalCols += count($rows);
    if (count($rows) !== $spec['cols']) {
        $fail("V2 {$table} 字段数 " . count($rows) . " != {$spec['cols']}");
    } else {
        $pass("V2 {$table} 字段数 " . $spec['cols']);
    }

    // V9 列注释（仅对设计规定了 COMMENT 的表强制；T04 的 runtime_state / pending_op 未规定）
    if (!in_array($table, ['auth_runtime_state', 'auth_pending_op'], true)) {
        $checks++;
        $noComment = array_filter($rows, fn($r) => trim((string)$r['COLUMN_COMMENT']) === '');
        if ($noComment) {
            $fail("V9 {$table} 存在无注释字段：" . implode(',', array_column($noComment, 'COLUMN_NAME')));
        }
    }

    // V3 主键
    $checks++;
    $pk = $pdo->prepare("SELECT COLUMN_NAME FROM information_schema.STATISTICS
                         WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND INDEX_NAME = 'PRIMARY' ORDER BY SEQ_IN_INDEX");
    $pk->execute([$db, $table]);
    $pkCols = $pk->fetchAll(PDO::FETCH_COLUMN);
    if ($pkCols !== $spec['pk']) {
        $fail("V3 {$table} 主键 [" . implode(',', $pkCols) . "] 期望 [" . implode(',', $spec['pk']) . ']');
    } else {
        $pass("V3 {$table} 主键 " . implode(',', $pkCols));
    }

    // V4 唯一键
    $checks++;
    foreach ($spec['uk'] as $uk) {
        $q = $pdo->prepare('SELECT COUNT(*) FROM information_schema.STATISTICS
                            WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND INDEX_NAME = ? AND NON_UNIQUE = 0');
        $q->execute([$db, $table, $uk]);
        if ((int)$q->fetchColumn() === 0) {
            $fail("V4 {$table} 缺少唯一键 {$uk}");
        }
    }
    if ($spec['uk']) {
        $pass("V4 {$table} 唯一键 " . implode(',', $spec['uk']));
    }

    // V5 普通索引
    $checks++;
    foreach ($spec['idx'] as $idx) {
        $q = $pdo->prepare('SELECT COUNT(*) FROM information_schema.STATISTICS
                            WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND INDEX_NAME = ?');
        $q->execute([$db, $table, $idx]);
        if ((int)$q->fetchColumn() === 0) {
            $fail("V5 {$table} 缺少索引 {$idx}");
        }
    }
    if ($spec['idx']) {
        $pass("V5 {$table} 普通索引 " . implode(',', $spec['idx']));
    }

    // V7 ascii 列
    foreach ($asciiCols[$table] ?? [] as $col) {
        $checks++;
        $found = null;
        foreach ($rows as $r) {
            if ($r['COLUMN_NAME'] === $col) {
                $found = $r;
                break;
            }
        }
        if ($found === null) {
            $fail("V7 {$table}.{$col} 不存在");
        } elseif (strtolower((string)$found['CHARACTER_SET_NAME']) !== 'ascii'
            || strtolower((string)$found['COLLATION_NAME']) !== 'ascii_bin') {
            $fail("V7 {$table}.{$col} 字符集 " . $found['CHARACTER_SET_NAME'] . '/' . $found['COLLATION_NAME'] . ' 期望 ascii/ascii_bin');
        }
    }
}

// V6 生成列
$checks++;
$gen = $pdo->prepare("SELECT EXTRA, GENERATION_EXPRESSION FROM information_schema.COLUMNS
                      WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'sys_role' AND COLUMN_NAME = 'super_uniq'");
$gen->execute([$db]);
$g = $gen->fetch(PDO::FETCH_ASSOC);
if (!$g) {
    $fail('V6 sys_role.super_uniq 不存在');
} elseif (!str_contains(strtoupper((string)$g['EXTRA']), 'STORED')) {
    $fail('V6 super_uniq 不是 STORED：' . $g['EXTRA']);
} elseif (stripos((string)$g['GENERATION_EXPRESSION'], 'is_super') === false) {
    $fail('V6 super_uniq 表达式异常：' . $g['GENERATION_EXPRESSION']);
} else {
    $pass('V6 super_uniq 生成列 STORED，表达式含 is_super');
}

// V8 无外键
$checks++;
$fk = $pdo->prepare('SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = ?');
$fk->execute([$db]);
if ((int)$fk->fetchColumn() !== 0) {
    $fail('V8 存在外键约束');
} else {
    $pass('V8 无外键');
}

// 总字段数
$checks++;
if ($totalCols !== 97) {
    $fail("V2 总字段数 {$totalCols} != 97");
} else {
    $pass('V2 总字段数 97');
}

echo "\n结果：{$checks} 项检查，" . (count($fails) ? count($fails) . ' 项失败' : '全部通过') . "\n";
exit(count($fails) ? 1 : 0);
