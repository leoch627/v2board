#!/bin/bash

if [ ! -d ".git" ]; then
  echo "Please deploy using Git."
  exit 1
fi

if ! command -v git &> /dev/null; then
    echo "Git is not installed! Please install git and try again."
    exit 1
fi

# 国内 IP 自动用 GitHub 镜像；GH_PROXY=前缀 可强制指定，GH_PROXY=none 关闭
GH_MIRROR="https://gh-proxy.com/"
gh_country() {
    local c
    c="$(curl -fsS -m 4 https://www.cloudflare.com/cdn-cgi/trace 2>/dev/null | sed -n 's/^loc=//p')"
    case "$c" in ""|XX) c="$(curl -fsS -m 4 https://ipinfo.io/country 2>/dev/null)" ;; esac
    case "$c" in [A-Z][A-Z]) echo "$c" ;; esac
}
if [ -z "${GH_PROXY:-}" ]; then
    case "$(gh_country)" in
        CN) GH_ORDER="mirror direct"; echo "检测到国内 IP，GitHub 下载改用 $GH_MIRROR" ;;
        "") GH_ORDER="direct mirror" ;;
        *)  GH_ORDER="direct" ;;
    esac
elif [ "$GH_PROXY" = none ]; then
    GH_ORDER="direct"
else
    GH_MIRROR="${GH_PROXY%/}/"; GH_ORDER="mirror direct"
fi
# 镜像下载的 composer.phar 必须和 GitHub API 公布的 SHA256 一致，否则不用
fetch_composer() {
    local url="https://github.com/composer/composer/releases/latest/download/composer.phar" way want got
    for way in $GH_ORDER; do
        rm -f composer.phar
        if [ "$way" = direct ]; then
            curl -fL --retry 2 --connect-timeout 15 -o composer.phar "$url" && return 0
            continue
        fi
        want="$(curl -fsSL --connect-timeout 10 -m 30 https://api.github.com/repos/composer/composer/releases/latest 2>/dev/null \
            | tr ',{}' '\n\n\n' | awk '/"name": *"/ { hit = ($0 ~ /"name": *"composer\.phar"/) }
                hit && /"digest": *"sha256:/ { sub(/.*sha256:/, ""); sub(/".*/, ""); print; exit }')"
        [ -n "$want" ] || { echo "拿不到 composer.phar 的官方校验值，跳过镜像" >&2; continue; }
        curl -fL --retry 2 --connect-timeout 15 -o composer.phar "${GH_MIRROR}$url" || continue
        got="$(sha256sum composer.phar | awk '{print $1}')"
        [ "$got" = "$want" ] && return 0
        echo "镜像下载的 composer.phar 校验失败，已丢弃" >&2
    done
    rm -f composer.phar
    echo "composer.phar 下载失败，请检查网络" >&2
    return 1
}

# 从 origin 更新。走镜像时先核对提交号和 GitHub API 一致，再覆盖本地代码
update_code() {
    local origin slug way want got
    origin="$(git config --get remote.origin.url)" || return 1
    slug="$(printf '%s' "$origin" | sed -n 's#^https://github\.com/\([^/]*/[^/]*\)$#\1#p' | sed 's#\.git$##')"
    for way in $GH_ORDER; do
        if [ "$way" = direct ]; then
            git fetch --all && git reset --hard origin/master && return 0
            continue
        fi
        [ -n "$slug" ] || continue   # origin 不是 https GitHub 地址，不套镜像
        want="$(curl -fsSL --connect-timeout 10 -m 30 -H 'Accept: application/vnd.github.sha' \
            "https://api.github.com/repos/$slug/commits/master" 2>/dev/null)"
        [ -n "$want" ] || { echo "拿不到 GitHub 上的提交号，跳过镜像" >&2; continue; }
        git -c "url.${GH_MIRROR}https://github.com/.insteadOf=https://github.com/" fetch origin || continue
        got="$(git rev-parse origin/master)"
        if [ "$got" != "$want" ]; then
            echo "镜像返回的代码（$got）和 GitHub（$want）不一致，已停止，本地代码未改动" >&2
            return 1
        fi
        git reset --hard "$want" && return 0
    done
    echo "拉取代码失败，已停止更新" >&2
    return 1
}

git config --global --add safe.directory $(pwd)
# 先下好 composer 再动代码：下载失败时面板保持原样
fetch_composer || exit 1
update_code || exit 1
rm -rf composer.lock
php composer.phar update -vvv

php_main_version=$(php -v | head -n 1 | cut -d ' ' -f 2 | cut -d '.' -f 1)
if [ $php_main_version -ge 8 ]; then
    php composer.phar require joanhey/adapterman
    if ! php -m | grep -q "pcntl"; then
        echo "Adding pcntl extension to cli-php.ini"
        sed -i '/extension=redis.so/a extension=pcntl.so' cli-php.ini
    fi
    php -c cli-php.ini webman.php stop
    echo "Webman stopped.Please restart it by yourself."
fi

php artisan v2board:update

if [ -f "/etc/init.d/bt" ]; then
  chown -R www $(pwd);
fi
