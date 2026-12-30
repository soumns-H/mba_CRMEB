<?php
declare(strict_types=1);

use think\migration\Migrator;

class CreateMemberLevelSettings extends Migrator
{
    public function up(): void
    {
        $this->execute(<<<'SQL'
CREATE TABLE member_level_settings (
    id TINYINT UNSIGNED PRIMARY KEY,
    revision INT UNSIGNED NOT NULL DEFAULT 0,
    tiers JSON NULL,
    updated_by BIGINT UNSIGNED NULL,
    updated_at DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='会员等级配置'
SQL);
        $this->execute('INSERT INTO member_level_settings (id) VALUES (1)');
        $this->execute(<<<'SQL'
INSERT INTO sys_permission(code, name, module) VALUES ('sys.member.level_manage', '管理会员等级', 'sys')
ON DUPLICATE KEY UPDATE is_deprecated=0
SQL);
        $this->execute(<<<'SQL'
INSERT INTO sys_role_permission (role_id,permission_id)
SELECT r.id,p.id FROM sys_role r JOIN sys_permission p ON p.code='sys.member.level_manage'
LEFT JOIN sys_role_permission old ON old.role_id=r.id AND old.permission_id=p.id
WHERE r.is_super=1 AND r.code='super_admin' AND old.role_id IS NULL
SQL);
    }

    public function down(): void
    {
        $this->execute("UPDATE sys_permission SET is_deprecated=1 WHERE code='sys.member.level_manage'");
        $this->execute('DROP TABLE member_level_settings');
    }
}
