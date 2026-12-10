CREATE TABLE `auth_audit_log` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT COMMENT '主键',
  `event_type` varchar(48) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '事件类型',
  `actor_user_id` bigint(20) unsigned DEFAULT NULL COMMENT '操作者，未登录为 NULL',
  `target_type` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT 'user|session|role|api_resource|空',
  `target_id` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '目标标识',
  `result` varchar(16) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'success|failure',
  `request_id` varchar(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT '请求ID（沿用T01：8-64字符 [A-Za-z0-9_-]，大小写敏感）',
  `operation_id` varchar(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL COMMENT '恢复幂等键（关键安全操作）；普通事件为 NULL',
  `ip` varchar(45) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '来源IP',
  `user_agent` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT 'UA',
  `meta` json DEFAULT NULL COMMENT '白名单字段，<=2KB(UTF-8字节)',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '发生时间',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_operation` (`operation_id`),
  KEY `idx_event_created` (`event_type`,`created_at`),
  KEY `idx_actor_created` (`actor_user_id`,`created_at`),
  KEY `idx_request` (`request_id`),
  KEY `idx_created_at` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='安全审计日志';

CREATE TABLE `auth_pending_op` (
  `operation_id` varchar(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `intent_type` varchar(32) COLLATE ascii_bin NOT NULL COMMENT 'replay_candidate|admin_revoke',
  `request_id` varchar(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `session_id` char(26) COLLATE ascii_bin NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `actor_user_id` bigint(20) unsigned DEFAULT NULL,
  `end_reason` varchar(32) COLLATE ascii_bin NOT NULL,
  `event_type` varchar(48) COLLATE ascii_bin NOT NULL,
  `presented_token_hash` char(64) COLLATE ascii_bin DEFAULT NULL,
  `observed_hash_slot` varchar(8) COLLATE ascii_bin DEFAULT NULL,
  `observed_rotated_at` datetime DEFAULT NULL,
  `observed_grace_used` tinyint(3) unsigned DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `attempts` int(10) unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`operation_id`),
  KEY `idx_created` (`created_at`),
  KEY `idx_session` (`session_id`)
) ENGINE=InnoDB DEFAULT CHARSET=ascii COLLATE=ascii_bin COMMENT='待完成的认证安全操作';

CREATE TABLE `auth_runtime_state` (
  `id` tinyint(3) unsigned NOT NULL COMMENT '固定为1',
  `state` varchar(16) COLLATE ascii_bin NOT NULL DEFAULT 'healthy' COMMENT 'healthy|tripped',
  `generation` bigint(20) unsigned NOT NULL DEFAULT '1' COMMENT '每次恢复+1',
  `tripped_at` datetime DEFAULT NULL COMMENT '最近触发时间',
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=ascii COLLATE=ascii_bin COMMENT='认证运行时状态（单行）';

CREATE TABLE `auth_session` (
  `id` char(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT '会话ID（26位大写Crockford Base32 ULID，即JWT sid）',
  `user_id` bigint(20) unsigned NOT NULL COMMENT '用户ID',
  `current_token_hash` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT '当前Refresh摘要（小写hex SHA-256）',
  `prev_token_hash` char(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL COMMENT '上一代摘要（宽限重放识别）',
  `rotated_at` datetime DEFAULT NULL COMMENT '上次轮换时间',
  `grace_used` tinyint(3) unsigned NOT NULL DEFAULT '0' COMMENT '本代宽限是否已用',
  `last_seen_at` datetime NOT NULL COMMENT '最近Refresh成功时间（登录时初始化）',
  `absolute_expires_at` datetime NOT NULL COMMENT '绝对过期（登录+8h）',
  `status` varchar(16) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'active' COMMENT 'active|revoked|expired',
  `end_reason` varchar(32) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '终止原因（9种）',
  `ended_at` datetime DEFAULT NULL COMMENT '终止时刻',
  `login_ip` varchar(45) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '登录IP',
  `user_agent` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT 'UA',
  `device_label` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '设备标识',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_current_token` (`current_token_hash`),
  UNIQUE KEY `uk_prev_token` (`prev_token_hash`),
  KEY `idx_user_status` (`user_id`,`status`),
  KEY `idx_user_seen` (`user_id`,`last_seen_at`),
  KEY `idx_absolute_expires` (`absolute_expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='登录会话';

CREATE TABLE `migrations` (
  `version` bigint(20) NOT NULL,
  `migration_name` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `start_time` timestamp NULL DEFAULT NULL,
  `end_time` timestamp NULL DEFAULT NULL,
  `breakpoint` tinyint(1) NOT NULL DEFAULT '0',
  PRIMARY KEY (`version`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `sys_menu` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT COMMENT '主键',
  `parent_id` bigint(20) unsigned NOT NULL DEFAULT '0' COMMENT '父级ID，0=根',
  `type` varchar(16) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'directory|menu',
  `name` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '标题',
  `path` varchar(128) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '前端路由路径',
  `component` varchar(128) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '前端组件标识',
  `icon` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '图标',
  `sort` int(11) NOT NULL DEFAULT '0' COMMENT '排序',
  `permission_code` varchar(128) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '可见性过滤用，不参与API授权',
  `status` tinyint(3) unsigned NOT NULL DEFAULT '1' COMMENT '1=启用（参与下发）0=停用',
  `visible` tinyint(3) unsigned NOT NULL DEFAULT '1' COMMENT '1=导航展示 0=隐藏',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_path` (`path`),
  KEY `idx_parent` (`parent_id`),
  KEY `idx_status` (`status`)
) ENGINE=InnoDB AUTO_INCREMENT=6 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='菜单';

CREATE TABLE `sys_permission` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT COMMENT '主键',
  `code` varchar(128) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '权限码 module.resource.action',
  `name` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '权限名称',
  `module` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '归属模块',
  `is_deprecated` tinyint(3) unsigned NOT NULL DEFAULT '0' COMMENT '1=已废弃',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_code` (`code`),
  KEY `idx_module` (`module`),
  KEY `idx_deprecated` (`is_deprecated`)
) ENGINE=InnoDB AUTO_INCREMENT=22 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='权限字典';

CREATE TABLE `sys_role` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT COMMENT '主键',
  `code` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '角色标识（代码引用）',
  `name` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '角色名称',
  `is_super` tinyint(3) unsigned NOT NULL DEFAULT '0' COMMENT '1=超管 0=普通',
  `super_uniq` tinyint(4) GENERATED ALWAYS AS (if((`is_super` = 1),1,NULL)) STORED COMMENT '超管全局唯一辅助列',
  `status` tinyint(3) unsigned NOT NULL DEFAULT '1' COMMENT '1=启用 0=禁用',
  `sort` int(11) NOT NULL DEFAULT '0' COMMENT '排序',
  `remark` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '备注',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_code` (`code`),
  UNIQUE KEY `uk_super` (`super_uniq`),
  KEY `idx_status` (`status`)
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='系统角色';

CREATE TABLE `sys_role_menu` (
  `role_id` bigint(20) unsigned NOT NULL COMMENT '角色ID',
  `menu_id` bigint(20) unsigned NOT NULL COMMENT '菜单ID',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '绑定时间',
  PRIMARY KEY (`role_id`,`menu_id`),
  KEY `idx_menu` (`menu_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='角色-菜单';

CREATE TABLE `sys_role_permission` (
  `role_id` bigint(20) unsigned NOT NULL COMMENT '角色ID',
  `permission_id` bigint(20) unsigned NOT NULL COMMENT '权限ID',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '绑定时间',
  PRIMARY KEY (`role_id`,`permission_id`),
  KEY `idx_permission` (`permission_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='角色-权限';

CREATE TABLE `sys_user` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT COMMENT '主键',
  `username` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '登录名（ASCII 小写 3-64）',
  `password_hash` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'Argon2id 哈希',
  `nickname` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '展示名',
  `email` varchar(128) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '联系邮箱（不唯一）',
  `status` tinyint(3) unsigned NOT NULL DEFAULT '1' COMMENT '1=启用 0=禁用',
  `must_change_password` tinyint(3) unsigned NOT NULL DEFAULT '0' COMMENT '1=下次登录必须改密',
  `last_login_at` datetime DEFAULT NULL COMMENT '最近登录成功时间',
  `password_changed_at` datetime DEFAULT NULL COMMENT '用户本人最近成功完成密码修改的时间（管理员重置不更新）',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_username` (`username`),
  KEY `idx_status` (`status`)
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='系统用户';

CREATE TABLE `sys_user_role` (
  `user_id` bigint(20) unsigned NOT NULL COMMENT '用户ID',
  `role_id` bigint(20) unsigned NOT NULL COMMENT '角色ID',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '绑定时间',
  PRIMARY KEY (`user_id`,`role_id`),
  KEY `idx_role` (`role_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='用户-角色';

