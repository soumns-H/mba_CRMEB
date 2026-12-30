<?php

// +----------------------------------------------------------------------
// | 权限声明目录（唯一事实来源）
// | 结构：code => name；module 由 code 首段推导
// +----------------------------------------------------------------------

return [
    'codes' => [
        // 营销管理
        'marketing.exchange.read' => '查看兑换订单',
        'marketing.exchange.verify' => '核销兑换订单',
        'marketing.product.read' => '查看积分商品',
        'marketing.product.create' => '新增积分商品',
        'marketing.product.update' => '编辑积分商品',
        'marketing.product.publish' => '上下架积分商品',
        'marketing.product.delete' => '删除积分商品',
        'marketing.coupon.read'   => '查看优惠券',
        'marketing.coupon.create' => '新增优惠券',
        'marketing.coupon.update' => '编辑优惠券',
        'marketing.coupon.delete' => '删除优惠券',
        'marketing.coupon.issue'  => '发放优惠券',
        'marketing.coupon.redeem' => '核销优惠券',
        'marketing.coupon.undo_redeem' => '撤销优惠券核销',
        // sys
        'sys.member.level_manage'   => '管理会员等级',
        'sys.member.points_adjust'  => '调整会员积分',
        'sys.member.points_reverse' => '回退会员积分',
        'sys.member.read'          => '查看会员',
        'sys.member.create'        => '新增会员',
        'sys.member.update'        => '编辑会员',
        'sys.member.delete'        => '删除会员',
        'sys.user.read'            => '查看用户',
        'sys.user.create'          => '创建用户',
        'sys.user.update'          => '编辑用户',
        'sys.user.delete'          => '删除用户',
        'sys.user.disable'         => '禁用/启用用户',
        'sys.user.assign_role'     => '分配角色',
        'sys.user.reset_password'  => '重置用户密码',
        'sys.role.read'            => '查看角色',
        'sys.role.create'          => '创建角色',
        'sys.role.update'          => '编辑角色',
        'sys.role.delete'          => '删除角色',
        'sys.role.bind_permission' => '绑定权限',
        'sys.role.bind_menu'       => '绑定菜单',
        'sys.permission.read'      => '查看权限清单',
        'sys.menu.read'            => '查看菜单',
        'sys.menu.create'          => '创建菜单',
        'sys.menu.update'          => '编辑菜单',
        'sys.menu.delete'          => '删除菜单',
        'sys.session.read'         => '查看他人会话',
        'sys.session.revoke'       => '强制下线他人会话',
        'sys.audit.read'           => '查看审计日志',
        // auth
        'auth.session.read'        => '查看自己的会话',
        'auth.session.revoke'      => '撤销自己的会话',
    ],
];
