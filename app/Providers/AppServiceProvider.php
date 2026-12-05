<?php

namespace App\Providers;

use App\Support\MailSettings;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureRateLimiting();

        /*
         * SMTP 存在 `settings` 表里（后台可改），所以每台服务器都得在启动时把
         * 它写进 config，`Mail` 门面才会按运维填的服务器发信。没配就什么都不做，
         * 保持 `.env` 里 `MAIL_MAILER=log` 的默认行为。
         */
        MailSettings::apply();
    }

    /**
     * Throttle for the login form.
     *
     * Two buckets, because either one alone is wrong: keying only by IP locks
     * out everybody behind the same NAT as soon as one of them mistypes their
     * password, and keying only by account lets an attacker lock a known
     * account out from anywhere. The pair covers both without letting a single
     * address spray credentials across many accounts.
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('login', static function (Request $request): array {
            /*
             * `email` is untrusted input and may arrive as an array
             * (`email[]=x`). Casting that to string raised "Array to string
             * conversion", which Laravel turns into a 500 on an unauthenticated
             * route — and the crash happened before the attempt was counted.
             */
            $email = $request->input('email');
            $key = is_string($email) ? Str::lower(trim($email)) : '';

            return [
                Limit::perMinute(5)->by('login:'.$key.'|'.$request->ip()),
                Limit::perMinute(30)->by('login-ip:'.$request->ip()),
            ];
        });

        /*
         * Throttle for the registration form.
         *
         * Registration was unthrottled: one script could create accounts as
         * fast as it could post the form. Three per minute per address is far
         * above what a household or an office NAT needs and far below what a
         * signup flood requires.
         *
         * The per-email bucket mirrors the login limiter: it stops repeated
         * submissions of the same address (each of which allocates nothing but
         * still costs a validation query) without penalising a shared address
         * that happens to register several different people.
         */
        RateLimiter::for('register', static function (Request $request): array {
            // `email` is untrusted input and may arrive as an array
            // (`email[]=x`); casting that to string would be a 500 here.
            $email = $request->input('email');
            $key = is_string($email) ? Str::lower(trim($email)) : '';

            return [
                Limit::perMinute(3)->by('register-ip:'.$request->ip()),
                Limit::perMinute(3)->by('register:'.$key.'|'.$request->ip()),
            ];
        });
    }
}
