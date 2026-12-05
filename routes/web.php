<?php

use App\Http\Controllers\Admin\AnnouncementController as AdminAnnouncementController;
use App\Http\Controllers\Admin\DashboardController as AdminDashboardController;
use App\Http\Controllers\Admin\NodeController as AdminNodeController;
use App\Http\Controllers\Admin\OrderController as AdminOrderController;
use App\Http\Controllers\Admin\PlanController as AdminPlanController;
use App\Http\Controllers\Admin\SettingController as AdminSettingController;
use App\Http\Controllers\Admin\TicketController as AdminTicketController;
use App\Http\Controllers\Admin\UpdateController as AdminUpdateController;
use App\Http\Controllers\Admin\UserController as AdminUserController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\PasswordResetController;
use App\Http\Controllers\Auth\RegisterController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\EmailVerificationController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\NodeInstallController;
use App\Http\Controllers\PlanController;
use App\Http\Controllers\SubscriptionController;
use App\Http\Controllers\SubscriptionTokenController;
use App\Http\Controllers\TicketController;
use Illuminate\Support\Facades\Route;

Route::get('/', HomeController::class)->name('home');

/*
| The node installer script. Unauthenticated because it is fetched by a bare
| `curl` on a fresh server; the single-use token in the path is the credential.
| Throttled so the endpoint cannot be used to grind through tokens.
*/
Route::get('/nodes/install/{token}', NodeInstallController::class)
    ->middleware('throttle:30,1')
    ->name('nodes.install');

// Every client polls this feed, so it is throttled per IP. Without a limit a
// single script could pull the whole node list thousands of times a minute.
Route::get('/subscription/{token}', SubscriptionController::class)
    ->middleware('throttle:60,1')
    ->name('subscription.show');

// 邮箱验证：链接在邮件里，所以是游客可访问的。`signed` 校验过期与签名，
// 限流挡住有人拿它暴力枚举 id/hash。
Route::get('/email/verify/{id}/{hash}', [EmailVerificationController::class, 'verify'])
    ->middleware(['signed', 'throttle:12,1'])
    ->name('verification.verify');

// 重发验证邮件：登录页上的游客按钮。按 IP 限流，且不区分邮箱是否存在。
Route::post('/email/verification/resend', [EmailVerificationController::class, 'resend'])
    ->middleware('throttle:6,1')
    ->name('verification.resend');

Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'create'])->name('login');
    // Throttled per (account, IP) and per IP: without a limit the form
    // accepted unlimited password guesses.
    Route::post('/login', [LoginController::class, 'store'])->middleware('throttle:login')->name('login.store');
    Route::get('/register', [RegisterController::class, 'create'])->name('register');
    // Throttled per IP: without a limit the form created unlimited accounts.
    Route::post('/register', [RegisterController::class, 'store'])->middleware('throttle:register')->name('register.store');

    /*
     * 密码找回。令牌的过期（60 分钟）、节流（60 秒）与一次性由 `Password`
     * broker 负责；这里只加一层按 IP 的限流，挡住拿邮箱列表刷接口的人。
     */
    Route::get('/forgot-password', [PasswordResetController::class, 'request'])->name('password.request');
    Route::post('/forgot-password', [PasswordResetController::class, 'email'])
        ->middleware('throttle:6,1')
        ->name('password.email');
    Route::get('/reset-password/{token}', [PasswordResetController::class, 'edit'])->name('password.reset');
    Route::post('/reset-password', [PasswordResetController::class, 'update'])
        ->middleware('throttle:6,1')
        ->name('password.update');
});

Route::middleware(['auth', 'active'])->group(function () {
    Route::post('/logout', [LoginController::class, 'destroy'])->name('logout');

    Route::get('/dashboard', DashboardController::class)->name('dashboard');

    // `sub_token` is a bearer secret; rotating it revokes a leaked feed URL.
    Route::post('/subscription/rotate', SubscriptionTokenController::class)->name('subscription.rotate');

    Route::get('/plans', [PlanController::class, 'index'])->name('plans');
    // Order creation is throttled: unlimited calls stacked unlimited pending
    // orders on the account.
    Route::post('/plans/{plan}/subscribe', [PlanController::class, 'store'])
        ->middleware('throttle:20,1')
        ->name('plans.subscribe');
    Route::get('/orders/{subscription}', [PlanController::class, 'checkout'])->name('plans.checkout');
    Route::post('/orders/{subscription}/pay', [PlanController::class, 'pay'])->name('plans.pay');

    /*
     * 工单：只能看到自己的。限流是为了挡住"提一百个工单"这种骚扰，
     * 正常用户一天也不会碰到 10 次。
     */
    Route::get('/tickets', [TicketController::class, 'index'])->name('tickets.index');
    Route::post('/tickets', [TicketController::class, 'store'])->middleware('throttle:10,1')->name('tickets.store');
    Route::get('/tickets/{ticket}', [TicketController::class, 'show'])->name('tickets.show');
    Route::post('/tickets/{ticket}/messages', [TicketController::class, 'reply'])->middleware('throttle:20,1')->name('tickets.reply');
    Route::post('/tickets/{ticket}/close', [TicketController::class, 'close'])->name('tickets.close');
});

Route::middleware(['auth', 'active', 'admin'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('/', AdminDashboardController::class)->name('dashboard');

    Route::get('/users', [AdminUserController::class, 'index'])->name('users.index');
    Route::get('/users/{user}', [AdminUserController::class, 'show'])->name('users.show');
    Route::put('/users/{user}', [AdminUserController::class, 'update'])->name('users.update');
    Route::delete('/users/{user}', [AdminUserController::class, 'destroy'])->name('users.destroy');

    Route::get('/nodes', [AdminNodeController::class, 'index'])->name('nodes.index');
    // One click, no form: the panel fills in port, cipher, group and a
    // placeholder name. The operator only pastes the returned command.
    Route::post('/nodes/quick', [AdminNodeController::class, 'quickProvision'])->name('nodes.quick');
    Route::post('/nodes/provision', [AdminNodeController::class, 'provision'])->name('nodes.provision');
    Route::post('/nodes', [AdminNodeController::class, 'store'])->name('nodes.store');
    Route::put('/nodes/{node}', [AdminNodeController::class, 'update'])->name('nodes.update');
    Route::delete('/nodes/{node}', [AdminNodeController::class, 'destroy'])->name('nodes.destroy');
    // `nodes.password` is the bearer key its agent reports with; rotating it
    // revokes a leaked key.
    Route::post('/nodes/{node}/rotate', [AdminNodeController::class, 'rotate'])->name('nodes.rotate');
    // 轮换 REALITY 密钥：会让该节点的所有客户端失效，后台会先确认一次。
    Route::post('/nodes/{node}/reality', [AdminNodeController::class, 'rotateReality'])->name('nodes.reality.rotate');
    // 立即探测伪装目标（平时由节点心跳带着做，不需要 cron）。
    Route::post('/nodes/{node}/reality/check', [AdminNodeController::class, 'checkReality'])->name('nodes.reality.check');

    Route::get('/plans', [AdminPlanController::class, 'index'])->name('plans.index');
    Route::post('/plans', [AdminPlanController::class, 'store'])->name('plans.store');
    Route::put('/plans/{plan}', [AdminPlanController::class, 'update'])->name('plans.update');
    Route::delete('/plans/{plan}', [AdminPlanController::class, 'destroy'])->name('plans.destroy');

    Route::get('/orders', [AdminOrderController::class, 'index'])->name('orders.index');
    Route::put('/orders/{order}', [AdminOrderController::class, 'update'])->name('orders.update');
    // 退款：把钱退回用户余额，不回收已发出的服务周期。
    Route::post('/orders/{order}/refund', [AdminOrderController::class, 'refund'])->name('orders.refund');

    Route::get('/announcements', [AdminAnnouncementController::class, 'index'])->name('announcements.index');
    Route::post('/announcements', [AdminAnnouncementController::class, 'store'])->name('announcements.store');
    Route::put('/announcements/{announcement}', [AdminAnnouncementController::class, 'update'])->name('announcements.update');
    Route::delete('/announcements/{announcement}', [AdminAnnouncementController::class, 'destroy'])->name('announcements.destroy');

    // 工单：回复写进 ticket_messages.is_staff，关闭是显式动作。
    Route::get('/tickets', [AdminTicketController::class, 'index'])->name('tickets.index');
    Route::get('/tickets/{ticket}', [AdminTicketController::class, 'show'])->name('tickets.show');
    Route::post('/tickets/{ticket}/messages', [AdminTicketController::class, 'reply'])->name('tickets.reply');
    Route::put('/tickets/{ticket}', [AdminTicketController::class, 'update'])->name('tickets.update');

    // 站点设置：名称、标语、客服邮箱、配色风格与站点图标。存在 `settings`
    // 表里，改完立刻生效，不需要登服务器改 `.env` 再 `config:cache`。
    Route::get('/settings', [AdminSettingController::class, 'index'])->name('settings.index');
    Route::post('/settings', [AdminSettingController::class, 'update'])->name('settings.update');
    Route::post('/settings/icon', [AdminSettingController::class, 'uploadIcon'])->name('settings.icon');
    Route::delete('/settings/icon', [AdminSettingController::class, 'destroyIcon'])->name('settings.icon.destroy');
    // SMTP：存在 settings 表里，改完即时生效；测试邮件用来验证端口/加密/授权码。
    Route::post('/settings/mail', [AdminSettingController::class, 'saveMail'])->name('settings.mail');
    Route::post('/settings/mail/test', [AdminSettingController::class, 'testMail'])->name('settings.mail.test');

    // System update: compare against the configured manifest, then apply.
    Route::get('/updates', [AdminUpdateController::class, 'index'])->name('updates.index');
    Route::post('/updates/check', [AdminUpdateController::class, 'check'])->name('updates.check');
    Route::post('/updates/source', [AdminUpdateController::class, 'saveSource'])->name('updates.source');
    Route::post('/updates/apply', [AdminUpdateController::class, 'apply'])->name('updates.apply');
    // 用最近一次备份回滚代码（不动数据库）。
    Route::post('/updates/rollback', [AdminUpdateController::class, 'rollback'])->name('updates.rollback');
});
