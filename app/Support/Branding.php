<?php

namespace App\Support;

use App\Models\Setting;

/**
 * The single source of the panel's identity: name, tagline, support address,
 * site icon and colour preset.
 *
 * Both the Blade shell (favicon, `<meta name="theme-color">`, the inline CSS
 * variables) and the Inertia shared props read from here, so a value can never
 * be applied to one and forgotten in the other.
 *
 * Every read goes through `Setting::get()`, which is cached and swallows a
 * missing table — the installer renders before the `settings` table exists.
 */
final class Branding
{
    public static function name(): string
    {
        return (string) (Setting::get('site_name') ?: config('app.name', 'Aero Panel'));
    }

    /**
     * The tagline, or an empty string when the operator cleared it.
     *
     * A stored empty string means "show nothing"; only a never-written setting
     * falls back to the default. `?:` would have collapsed both cases and made
     * the field impossible to clear.
     */
    public static function tagline(): string
    {
        $stored = Setting::get('site_tagline');

        return is_string($stored) ? $stored : '全球加速 · 一个面板管理所有节点';
    }

    /** Same rule as the tagline: cleared is empty, never-written is the default. */
    public static function supportEmail(): string
    {
        $stored = Setting::get('support_email');

        return is_string($stored) ? $stored : 'support@aero.test';
    }

    /** The uploaded icon as a root-relative URL, or null when the built-in mark is in use. */
    public static function iconUrl(): ?string
    {
        $stored = trim((string) (Setting::get('brand_icon_url') ?? ''));

        return $stored === '' ? null : $stored;
    }

    /**
     * The icon the page should link to.
     *
     * Falls back to an inline SVG of the panel's own mark, tinted with the
     * active preset's accent: a static file would keep showing the default
     * orange in the tab of a panel themed "ocean". Root-relative for uploads
     * because `asset()` would bake in `APP_URL`, which is wrong behind a proxy
     * or before the installer has written the domain.
     */
    public static function faviconUrl(): string
    {
        $uploaded = self::iconUrl();

        if ($uploaded !== null) {
            return $uploaded;
        }

        $preset = self::preset();

        $svg = sprintf(
            '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 32 32">'
            .'<rect width="32" height="32" rx="7" fill="%s"/>'
            .'<path d="M3 21.5 15.4 4.5c.5-.7 1.6-.5 1.8.3l2.3 9.4 8.5 3.3c.9.3.9 1.6 0 1.9l-9.3 3.2'
            .'-4.6 6.2c-.5.7-1.6.5-1.8-.3L10.6 18 4.3 22.9c-.8.6-1.9-.4-1.3-1.4Z" fill="%s"/>'
            .'</svg>',
            $preset['ink_950'],
            $preset['flare'],
        );

        return 'data:image/svg+xml,'.rawurlencode($svg);
    }

    /** The saved preset key, or the default when the stored value is unknown. */
    public static function presetKey(): string
    {
        $stored = (string) (Setting::get('theme_preset') ?? '');

        return array_key_exists($stored, self::allPresets()) ? $stored : self::defaultPreset();
    }

    /** @return array<string, string> */
    public static function preset(): array
    {
        return self::allPresets()[self::presetKey()];
    }

    /**
     * The subset of the palette the client needs to render a swatch.
     *
     * @return array{preset:string, flare:string, flare_deep:string, signal:string}
     */
    public static function theme(): array
    {
        $preset = self::preset();

        return [
            'preset' => self::presetKey(),
            'flare' => $preset['flare'],
            'flare_deep' => $preset['flare_deep'],
            'signal' => $preset['signal'],
        ];
    }

    /**
     * The CSS custom properties that implement the preset.
     *
     * These override the `@theme` tokens in `resources/css/app.css` because the
     * inline `<style>` block in the Blade shell comes after the bundled
     * stylesheet, so it wins on source order without any `!important`.
     *
     * The two glow colours and the selection tint are derived rather than
     * configured: a preset that only moved the accent would leave the old
     * accent's halo behind it.
     *
     * @return array<string, string>
     */
    public static function cssVariables(): array
    {
        $preset = self::preset();

        return [
            '--color-flare' => $preset['flare'],
            '--color-flare-deep' => $preset['flare_deep'],
            '--color-signal' => $preset['signal'],
            '--color-ink-950' => $preset['ink_950'],
            '--color-ink-900' => $preset['ink_900'],
            '--glow-a' => self::rgba($preset['flare'], 0.09),
            '--glow-b' => self::rgba($preset['signal'], 0.07),
            '--selection-bg' => self::rgba($preset['flare'], 0.28),
        ];
    }

    public static function metaColor(): string
    {
        return self::preset()['theme_color'];
    }

    /**
     * The presets as a list, for the admin picker.
     *
     * @return list<array{key:string, label:string, flare:string, signal:string}>
     */
    public static function presets(): array
    {
        $list = [];

        foreach (self::allPresets() as $key => $preset) {
            $list[] = [
                'key' => $key,
                'label' => $preset['label'],
                'flare' => $preset['flare'],
                'signal' => $preset['signal'],
            ];
        }

        return $list;
    }

    /** Absolute path of the directory uploaded icons are written to. */
    public static function iconDirectory(): string
    {
        return public_path((string) config('brand.icon_path', 'brand'));
    }

    /** The root-relative prefix an uploaded icon URL starts with. */
    public static function iconUrlPrefix(): string
    {
        return '/'.trim((string) config('brand.icon_path', 'brand'), '/').'/';
    }

    /** @return array<string, array<string, string>> */
    private static function allPresets(): array
    {
        $presets = config('brand.presets');

        return is_array($presets) ? $presets : [];
    }

    private static function defaultPreset(): string
    {
        $default = (string) config('brand.default_preset', 'console');

        return array_key_exists($default, self::allPresets())
            ? $default
            : (string) array_key_first(self::allPresets());
    }

    /** `#rrggbb` to `rgba(r, g, b, a)`; anything else is returned unchanged. */
    private static function rgba(string $hex, float $alpha): string
    {
        if (preg_match('/^#?([0-9a-f]{6})$/i', $hex, $matches) !== 1) {
            return $hex;
        }

        [$r, $g, $b] = array_map(
            static fn (string $chunk): int => (int) hexdec($chunk),
            str_split($matches[1], 2),
        );

        return sprintf('rgba(%d, %d, %d, %s)', $r, $g, $b, rtrim(rtrim(number_format($alpha, 3, '.', ''), '0'), '.'));
    }
}
