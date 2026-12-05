# 一键启动：MySQL（如未运行）+ Laravel 开发服务器
# 用法：  .\start.ps1
$ErrorActionPreference = 'Stop'

$tools = 'D:\TZZ\tools'
$php = Join-Path $tools 'php84\php.exe'
$mysqld = Join-Path $tools 'mysql80\bin\mysqld.exe'
$myini = Join-Path $tools 'mysql80\my.ini'
$app = Split-Path -Parent $MyInvocation.MyCommand.Path

foreach ($p in @($php, $mysqld, $myini)) {
    if (-not (Test-Path $p)) { throw "缺少依赖：$p" }
}

# MySQL 未监听 3306 时拉起
$listening = (Test-NetConnection 127.0.0.1 -Port 3306 -InformationLevel Quiet -WarningAction SilentlyContinue)
if (-not $listening) {
    Write-Host '启动 MySQL ...' -ForegroundColor Cyan
    Start-Process -FilePath $mysqld -ArgumentList "--defaults-file=$myini", '--console' -WindowStyle Hidden
    for ($i = 0; $i -lt 30; $i++) {
        Start-Sleep -Seconds 1
        if (Test-NetConnection 127.0.0.1 -Port 3306 -InformationLevel Quiet -WarningAction SilentlyContinue) { break }
    }
}
if (-not (Test-NetConnection 127.0.0.1 -Port 3306 -InformationLevel Quiet -WarningAction SilentlyContinue)) {
    throw 'MySQL 未能在 30 秒内就绪，请检查 D:\TZZ\tools\mysql-data\error.log'
}
Write-Host 'MySQL 就绪 (127.0.0.1:3306)' -ForegroundColor Green

Set-Location $app
Write-Host '启动 Laravel：http://127.0.0.1:8000' -ForegroundColor Cyan
& $php artisan serve --host=127.0.0.1 --port=8000