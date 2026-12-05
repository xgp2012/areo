<?php

namespace App\Http\Controllers;

use App\Support\Installer;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/**
 * The pre-installation wizard.
 *
 * Runs on a session-free route group: before installation there is no APP_KEY
 * and no database, so neither encrypted cookies nor the database session driver
 * can be used. State lives in a file-backed form token instead.
 */
class InstallController extends Controller
{
    public function __construct(private readonly Installer $installer) {}

    public function show(): View
    {
        return $this->render();
    }

    public function store(Request $request): View
    {
        if ($this->installer->isInstalled()) {
            return $this->render();
        }

        if (! $this->installer->verifyCsrf($request->input('csrf'))) {
            return $this->render([
                'errors' => ['表单已过期或来源不可信，请重新提交。'],
                'values' => $this->safeValues($request),
            ]);
        }

        /*
         * The submit button is disabled while a check fails, but that is only a
         * browser-side courtesy: a direct POST used to reach install() with a
         * missing vendor/ or an unwritable storage/ and fail halfway through.
         */
        if (! $this->installer->isReady($this->installer->checks())) {
            return $this->render([
                'errors' => ['运行环境检查未通过，请先修复页面上标记为未通过的项目，然后重新提交。'],
                'values' => $this->safeValues($request),
            ]);
        }

        $validated = $this->installer->validate($this->withDefaults($request));

        if ($validated['errors'] !== []) {
            return $this->render([
                'errors' => $validated['errors'],
                'values' => $this->safeValues($request),
            ]);
        }

        $result = $this->installer->install($validated['data']);

        if (! $result['ok']) {
            return $this->render([
                'errors' => $result['errors'],
                'logs' => $result['logs'],
                'values' => $this->safeValues($request),
            ]);
        }

        return $this->render([
            'success' => true,
            'logs' => $result['logs'],
        ]);
    }

    /* --------------------------------------------------------------------- */

    /** @param array<string, mixed> $overrides */
    private function render(array $overrides = []): View
    {
        $checks = $this->installer->checks();
        $installed = $this->installer->isInstalled();

        $payload = array_merge([
            'checks' => $checks,
            'errors' => [],
            'logs' => [],
            'values' => [
                'site_name' => 'Aero Panel',
                'site_url' => $this->guessUrl(),
                'db_host' => '127.0.0.1',
                'db_port' => '3306',
                'db_database' => '',
                'db_username' => '',
                'admin_name' => '',
                'admin_email' => '',
            ],
            'installed' => $installed,
            'success' => false,
            'canInstall' => ! $installed && $this->installer->isReady($checks),
            'csrf' => $installed ? '' : $this->installer->csrfToken(),
        ], $overrides);

        // A successful install closes the wizard; keep the lock page honest.
        if ($payload['success'] === true) {
            $payload['installed'] = false;
            $payload['canInstall'] = false;
            $payload['csrf'] = '';
        }

        return view('installer', $payload);
    }

    /**
     * Fill in what the operator should not have to type.
     *
     * The wizard exists so nobody has to hand-edit .env, so the fields that are
     * guessable are guessed: the site name falls back to a sane brand and the
     * database host/port are what 99% of 宝塔 installs use. Anything explicitly
     * posted still wins.
     *
     * site_url is deliberately not guessed here. It is a visible field whose
     * default already comes from the request, and silently refilling it on POST
     * would let a spoofed Host header decide APP_URL again — exactly what made
     * it a hidden field in the first place. An empty submission is reported by
     * validate() instead, so the operator sees it and fixes it.
     *
     * @return array<string, mixed>
     */
    private function withDefaults(Request $request): array
    {
        $input = $request->all();

        foreach ([
            'site_name' => 'Aero Panel',
            'db_host' => '127.0.0.1',
            'db_port' => '3306',
        ] as $key => $fallback) {
            if (trim((string) ($input[$key] ?? '')) === '') {
                $input[$key] = $fallback;
            }
        }

        // Trying to create the database is what most operators want: they made
        // an empty database in 宝塔 and may or may not have remembered to do it.
        $input['create_database'] = $request->has('create_database');

        return $input;
    }

    /**
     * Re-displayed field values. Secrets are never carried back into the page.
     *
     * @return array<string, string>
     */
    private function safeValues(Request $request): array
    {
        return [
            'site_name' => (string) $request->input('site_name', ''),
            'site_url' => (string) $request->input('site_url', ''),
            'db_host' => (string) $request->input('db_host', ''),
            'db_port' => (string) $request->input('db_port', ''),
            'db_database' => (string) $request->input('db_database', ''),
            'db_username' => (string) $request->input('db_username', ''),
            'admin_name' => (string) $request->input('admin_name', ''),
            'admin_email' => (string) $request->input('admin_email', ''),
        ];
    }

    /**
     * A starting value for the 站点地址 field.
     *
     * Only ever a suggestion pre-filled into an editable input: the Host header
     * is attacker-controlled, so the posted value — not this — is what reaches
     * APP_URL.
     */
    private function guessUrl(): string
    {
        $host = request()->getHttpHost();

        if ($host === '') {
            return 'http://localhost';
        }

        return request()->getScheme().'://'.$host;
    }
}
