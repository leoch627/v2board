# 按套餐限制同时在线

节点上报的在线 IP 按网段计数（IPv4 /24、IPv6 /64，双栈设备只算一台）。先到的网段占名额，连续超过上限 10 分钟才算超限。同一 Wi-Fi 下的多台设备分不出来，只算一台。

每分钟执行一次 `check:onlineLimit`，不建表，不改用户数据。套餐和用户的「设备数限制」请保持为空，那是上游原来的按 IP 数限制，和这里无关。

## 设置（.env）

| 变量 | 默认 | 说明 |
| --- | --- | --- |
| `ONLINE_LIMIT_MODE` | `off` | `off` 关闭；`record` 仅记录；`enforce` 把已占名额的网段下发给节点，由节点拒绝新网段 |
| `ONLINE_LIMIT_PLANS` | 空 | `套餐ID:上限`，例如 `4:3,5:5`；没写的套餐不限制 |
| `ONLINE_LIMIT_AFTER` | `600` | 连续超限多少秒才算超，最小 60 |
| `ONLINE_LIMIT_IGNORE` | 空 | 不计的 IP 或网段，逗号分隔，例如中转机 |

同一时刻有 5 个以上用户在用的 IP 当作没开 PROXY protocol 的中转，自动不计；内网地址也不计。

改完 `.env` 后配置缓存里的 `online_limit` 也要更新：`php artisan config:cache`，或只替换 `bootstrap/cache/config.php` 里的这一个键（不影响其他设置）。只有支持 `net_limit` 的 v2node 才会执行 `enforce`，旧版节点忽略它。

## 规则

- 网段约 2 分钟没有上报就让出名额，由排队的网段补上。
- 中断不到 3 分钟仍算连续超限。
- 超限后，名额一直占满就保持拦截；有空位时解除，再次超限重新计 10 分钟。
- 切到 `off` 或 `record` 后，节点下次拉取时（约 1 分钟）停止拦截。

## 记录

`storage/logs/online-limit.log`，每行一条 JSON，不含 IP 和邮箱，超过 5 MB 轮换，保留一份旧的（`.1`）。

- `start`：开始超限。`uid`、`plan_id`、`limit`、`family`（4 或 6）、`nets`（当时的网段数）、`nodes`（在线节点数）。
- `end`：解除。`duration` 是从判定超限到解除的秒数，`over` 是从首次多出网段到最后一次看到多余网段的秒数，`peak` 是最多网段数。

```
grep '"start"' storage/logs/online-limit.log | grep -o '"uid":[0-9]*' | sort | uniq -c | sort -rn
```
