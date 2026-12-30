<?php
declare(strict_types=1);

use think\migration\Migrator;

class AddWechatMemberAvatar extends Migrator
{
    public function up(): void
    {
        $this->execute("ALTER TABLE wechat_member ADD avatar TEXT CHARACTER SET ascii NULL COMMENT '会员头像 JPEG 缩略图 Data URI'");
    }

    public function down(): void
    {
        $this->execute('ALTER TABLE wechat_member DROP COLUMN avatar');
    }
}
