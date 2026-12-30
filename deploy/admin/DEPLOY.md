# 管理后台更新包

适用于已部署 ThinkPHP 后端、前端站点和 /api/ 代理的同机宝塔环境。只需 Python 3.6+ 标准库。不要上传到网站根目录。先核对部署目标，执行用户需有两个站点的文件读写权限。

把 admin.zip 上传到 /www/admin.zip，不解压，在宝塔终端执行

    python3 /www/admin.zip

当前默认前端地址为 http://47.119.136.160:23756，站点目录为 /www/wwwroot/47.119.136.160_23656，后端目录为 /www/wwwroot/47.119.136.160_23759。目录名沿用宝塔配置。HTTP 仅用于联调，正式使用前请配置 HTTPS。

工具在执行用户家目录下创建仅本人可访问的 admin-backup-* 目录，备份被改动的文件。若需回退，将其中的静态文件还原到前端目录，若有 .env 则还原至后端根目录，保留原属主和权限。妥善保管备份，不要对外提供。工具不清空旧资源，不改数据库、密钥或 Nginx 配置。

最后检查新版首页、/login、主脚本、/api/health 和匿名续期（预期 401）。HTTP 从本机回环访问前端监听端口，HTTPS 按真实域名校验证书。若仍提示来源不被允许，请确认 23756 的 /api/ 指向 23759 且后端使用上述 .env，重载相应 PHP-FPM 后只做检查

    python3 /www/admin.zip --check

若系统命令 python3 不存在，可使用宝塔的 /www/server/panel/pyenv/bin/python3。若服务器无法运行 Python，解压后只上传 dist 内的内容到前端目录（先资源后 index.html），在后端 .env 的全局 AUTH_TRUSTED_ORIGINS 中加入 http://47.119.136.160:23756，多个来源用英文逗号分隔。不要上传工具文件到站点根目录。

## 其他环境

生产包通过同源 /api/v1 调用接口。新地址不需要重新构建。变更目录时也可传 --web 和 --backend。HTTPS 部署启用 prod 和 Secure Cookie。切换域名或协议后，确认其他站点已停用再从 AUTH_TRUSTED_ORIGINS 移除不需要的旧来源。

    python3 /www/admin.zip --origin https://admin.example.com --web /www/wwwroot/admin --backend /www/wwwroot/api

已有 Nginx 配置正常时无需修改。新站点应先把 dist 内文件放到前端根目录，配置 location / 的 try_files $uri $uri/ /index.html; 和 location /api/ 的 proxy_pass http://127.0.0.1:23759;，端口按实际后端调整。仅代理到可信后端，不改写 Origin。

开发环境运行 npm run dev，在 frontend/.env.development.local 可设置 API_PROXY_TARGET=http://127.0.0.1:8000。默认开发站点为 http://127.0.0.1:5173。后端不配置 AUTH_TRUSTED_ORIGINS 时使用本机开发默认值。开发与生产使用各自的后端 .env，不要互相覆盖。

开发机从 management-system 目录执行 python deploy/admin/build.py 生成 releases/admin.zip，无需在服务器安装 Node。
