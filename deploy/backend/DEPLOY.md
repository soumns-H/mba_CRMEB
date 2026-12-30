# 认证密钥自动部署

适用于单机 ThinkPHP 后端。服务器的运行目录必须是项目的 public 子目录。

## 宝塔 open_basedir 兼容修复

已部署自动密钥版本的站点，将 auth-open-basedir-fix.zip 解压覆盖到后端根目录即可。压缩包只包含 app/auth/Support/KeyStore.php 和 config/auth-openssl.cnf。保留现有目录限制、keys 和 .env。正式环境的 .env 应设置 APP_DEBUG = false，避免向浏览器返回服务器堆栈。后续认证增量包和完整包已包含该修复。

## 当前站点修复

将 auth-auto-deploy.zip 解压合并到 /www/wwwroot/47.119.136.160_23759/，即包含 think 的后端目录，覆盖同名代码即可。不要清空目录。保留服务器 .env、keys、上传文件和数据库。若服务器本身有定制代码请先备份比对。无需执行数据库脚本或 auth:keygen。

首次访问 /api/health 会由站点 PHP 用户完成初始化和自检。接着打开管理端登录验证。关闭了 OPcache 文件更新检测的站点需要重载对应 PHP-FPM 以加载更新后的代码。

- 默认单机模式由 PHP 自动管理项目根目录 keys。没有密钥时创建本机独有的 RSA-3072 密钥对。重复解压不会覆盖该目录。备份该目录时移出公开站点并严格限制访问。
- 已有可用私钥则继续使用。目录和私钥权限异常时，会尝试收紧到 0700 和 0600。若有效公钥仍在，但原签名私钥丢失或因其他属主而不可读，会换用新编号并保留原公钥用于验证旧令牌。该流程不恢复丢失的原私钥。
- 明确撤销、仅验签以及损坏的登记表不会自动开启签发。原公钥损坏或缺失、仅剩 PEM 没有登记表时请恢复完整备份。若怀疑私钥泄露，需单独撤销旧密钥。
- 站点 PHP 用户需能创建或写入 keys 目录，并拥有维护文件权限的能力。若目录属于 root 且站点用户无法访问，请在宝塔把这个目录的所有者调整为该站点 PHP 运行用户。不要开放所有人读写权限。
- 显式设置 JWT_KEY_DIR 或 JWT_REGISTRY，或 JWT_AUTO_PROVISION = false 时采用手动管理。集群应使用一致的外部密钥和登记表。命令行不自动生成，避免迁移时生成仅终端用户能读取的文件。

## 完整后端包

management-backend-managed-keys.zip 含生产依赖，供后续完整更新。仅修复密钥时只用上面的增量包。后续更新在原目录合并文件并保留 keys 和 .env，按业务版本执行相应的数据库升级。开发机可从仓库根目录运行 python deploy/backend/build.py 重新打包。

全新建站仍需配置 PHP、站点和数据库。复制 .example.env 为 .env 并填写数据库、Redis、管理端可信来源及业务配置。正式站点启用 HTTPS 并同步设置 AUTH_COOKIE_PROFILE = prod 和 AUTH_COOKIE_SECURE = true。将 PHP 站点根目录设为 public，Nginx 伪静态可使用以下配置。

    if (!-e $request_filename) {
        rewrite ^(.*)$ /index.php?s=$1 last;
    }

空库安装时设置临时 SEED_ADMIN_PASSWORD，运行 php think migrate:run 和 php think seed:bootstrap，完成后移除临时密码。访问 /api/health 即可自动准备签名密钥。
