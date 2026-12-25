# v2node 一键部署和 Audit 下发

在上游代码上只加这一项功能，不建表，不改登录、下单、订阅和后台前端。

## 做了什么
- 面板提供 v2node 安装文件：`/api/v1/guest/v2node/deploy.sh`、`/latest`、`/{版本}/{文件}`。面板从 GitHub 下载并校验 SHA256 后缓存在 `storage/app/v2node`，最多留两个版本。
- 后台节点列表里 v2node 的安装命令改为直接运行 GitHub 上 leoch627/v2node 的部署脚本，填了 `V2NODE_AUDIT_TOKEN` 就自动带上 `--audit-token`。要从面板取程序包时，手动加 `--pkg-base https://面板地址/api/v1/guest/v2node`。
- 节点配置接口可以下发 Audit。默认不下发，返回内容与原来完全一样。

## 设置（.env，改完执行 `php artisan config:cache`）
| 变量 | 默认 | 说明 |
| --- | --- | --- |
| `V2NODE_DEPLOY_SOURCE` | 空 | `off` 恢复上游安装命令 |
| `V2NODE_API_HOST` | 空 | 节点访问面板的地址，留空用系统配置里的地址 |
| `V2NODE_AUDIT_MODE` | `off` | `on` 下发，`force_off` 强制关闭所有节点 |
| `V2NODE_AUDIT_TOKEN` | 空 | 与 analyzer 的 `NODE_INGEST_TOKEN` 一致。填了就写进安装命令；不会因此下发给现有节点 |
| `V2NODE_AUDIT_ENDPOINT` | analyzer 地址 | Audit 上报地址 |
| `V2NODE_AUDIT_INTERVAL` / `V2NODE_AUDIT_MAX_DESTS` | 60 / 50 | 上报周期（秒）、每用户目标数上限 |

## 上线
`storage` 要能被 php-fpm 用户写入（会自动建 `storage/app/v2node`），留约 130 MB。上线后执行 `php artisan config:cache`。
线上用了路由缓存，必须再执行 `php artisan route:clear`（或 `route:cache`），否则新的下载地址是 404。先备份 `bootstrap/cache/routes-v7.php`。
旧缓存生成之后改过的其他路由也会一起生效，清除前后要对比一遍（线上缓存是 2026-06-05 的，还有一个未跟踪的 `app/Http/Routes/V2/AdminRoute.php`）。
不要运行 `update.sh`，它会强制重置到 origin/master。

## 撤回
`git revert` 这个改动，或切回原提交，然后 `php artisan config:cache`，并把备份的路由缓存放回去（或再执行一次 `route:clear`）。没有数据库改动。`storage/app/v2node` 可以直接删掉。
