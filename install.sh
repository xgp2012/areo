#!/usr/bin/env bash
#
# Aero Panel 安装脚本（适用于宝塔面板 / 通用 Linux 服务器）
#
# 用法：
#   cd /www/wwwroot/sspanel
#   bash install.sh
#
# 脚本假设你已经通过宝塔安装好 PHP 8.3+、MySQL 8.0+，并在宝塔里建好了网站。
# 它只做「让网页安装程序能跑起来」所需的准备工作，其余交给 /install。
#
# 推荐流程：上传代码 → bash install.sh → 浏览器打开 https://域名/install
#
# 如果 public/build/manifest.json 已存在（发布包自带），
# 脚本不会要求安装 Node.js，服务器完全无需 Node。
#
# 重复执行是安全的：已存在的 .env 不会被覆盖。

set -euo pipefail

APP_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
cd "$APP_DIR"

info() { printf '\033[36m==>\033[0m %s\n' "$1"; }
warn() { printf '\033[33m[!]\033[0m %s\n' "$1"; }
fail() { printf '\033[31m[x]\033[0m %s\n' "$1" >&2; exit 1; }

# ---------------------------------------------------------------- 环境检查 ---
info "检查运行环境"

command -v php >/dev/null 2>&1 || fail "未找到 php，请先在宝塔「软件商店」安装 PHP 8.3 或更高版本"

PHP_VERSION="$(php -r 'echo PHP_VERSION;')"

php -r 'exit(version_compare(PHP_VERSION, "8.3.0", ">=") ? 0 : 1);' \
  || fail "PHP 版本为 ${PHP_VERSION}，本项目要求 8.3 或更高"

info "PHP ${PHP_VERSION}"

# Laravel 与 pdo_mysql 必需的扩展
REQUIRED_EXT=(ctype curl dom fileinfo filter hash mbstring openssl pcre session tokenizer xml pdo_mysql)
MISSING=()
for ext in "${REQUIRED_EXT[@]}"; do
  php -m | grep -qi "^${ext}$" || MISSING+=("$ext")
done

if [ ${#MISSING[@]} -gt 0 ]; then
  fail "缺少 PHP 扩展：${MISSING[*]}。请在宝塔「PHP 设置 → 安装扩展」中启用后重试"
fi

# 目录权限：宝塔的网站用户通常是 www
if [ "$(id -u)" -eq 0 ] && id www >/dev/null 2>&1; then
  info "设置 storage / bootstrap/cache 属主为 www:www"
  chown -R www:www storage bootstrap/cache
  chmod -R 775 storage bootstrap/cache
else
  chmod -R 775 storage bootstrap/cache 2>/dev/null || true
fi

# ---------------------------------------------------------------- 依赖安装 ---
HAVE_VENDOR=0
[ -f vendor/autoload.php ] && HAVE_VENDOR=1

if [ "$HAVE_VENDOR" -eq 0 ]; then
  command -v composer >/dev/null 2>&1 \
    || fail "vendor 目录缺失且未找到 composer。请在本地打包发布包（php artisan panel:package --with-vendor）后重新上传，或在宝塔安装 Composer"
  info "Composer $(composer --version 2>/dev/null | grep -oE '[0-9]+\.[0-9]+\.[0-9]+' | head -1)"
  info "安装 Composer 依赖（生产模式，不含 dev 包）"
  composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction
else
  info "vendor 目录已存在，跳过 composer install（如需重装请先删除 vendor）"
fi

# 前端资源：发布包已带 public/build，因此服务器不需要 Node.js
if [ -f public/build/manifest.json ]; then
  info "检测到 public/build/manifest.json，跳过前端构建（服务器无需 Node.js）"
else
  command -v node >/dev/null 2>&1 \
    || fail "缺少 public/build 且未找到 node。请在本地执行 npm run build 后重新上传，或使用 php artisan panel:package 生成发布包"
  command -v npm >/dev/null 2>&1 || fail "未找到 npm"

  NODE_MAJOR="$(node -v | sed 's/^v//' | cut -d. -f1)"
  if [ "$NODE_MAJOR" -lt 22 ]; then
    fail "Node 版本为 $(node -v)，Vite 8 需要 22.12 或更高"
  fi

  info "Node $(node -v) / npm $(npm -v)"
  info "安装前端依赖并构建静态资源"
  if [ -f package-lock.json ]; then
    npm ci --no-audit --no-fund
  else
    npm install --no-audit --no-fund
  fi
  npm run build
fi

# ---------------------------------------------------------------- 网页安装 ---
info "应用侧准备完成"

if [ -f storage/app/install.lock ]; then
  warn "检测到 storage/app/install.lock，说明已经安装过，/install 不会开放。"
  warn "如需重装：php artisan panel:unlock-installer --force"
else
  info "尚未安装，请在浏览器打开：https://你的域名/install"
  echo "  安装程序会在此页面完成：数据库连通性测试 → 建表 → 创建管理员 → 写入站点配置"
fi

info "完成"
echo
echo "接下来："
echo "  1. 宝塔「网站 → 设置 → 网站目录」把运行目录设为 /public"
echo "  2. 宝塔「网站 → 设置 → 伪静态」选择 laravel5，或粘贴 README 中的规则"
echo "  3. 宝塔「网站 → 设置 → SSL」申请证书并开启强制 HTTPS"
echo "  4. 浏览器访问 https://你的域名/install 完成网页安装"
echo
echo "说明："
echo "  - 网页安装会写入 .env 并自动生成 APP_KEY，无需手动执行 key:generate"
echo "  - 安装完成后 /install 会返回 404，避免被他人重装"
echo "  - 安装程序不会导入演示数据，站点从空白状态开始"
