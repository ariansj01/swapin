<?php
/** Session-scoped, observational first-touch attribution without storing URLs. */
declare(strict_types=1);

if (!function_exists('swaapin_acquisition_label')) {
    function swaapin_acquisition_label(mixed $value): string {
        if (!is_string($value)) {
            return '';
        }
        $value = strtolower(trim($value));
        return preg_match('/^[a-z0-9._-]{1,64}$/D', $value) ? $value : '';
    }
}

if (!function_exists('swaapin_acquisition_referrer')) {
    /** Return a coarse observed channel, never the full URL or referring host. */
    function swaapin_acquisition_referrer(string $referrer, string $siteHost): ?array {
        $parts = parse_url($referrer);
        if (!is_array($parts) || !in_array(strtolower((string)($parts['scheme'] ?? '')), ['http', 'https'], true)) {
            return null;
        }
        $host = strtolower(rtrim((string)($parts['host'] ?? ''), '.'));
        $siteHost = strtolower(rtrim($siteHost, '.'));
        if ($host === '' || $siteHost === '' || $host === $siteHost
            || str_ends_with($host, '.' . $siteHost)) {
            return null;
        }
        $searchHosts = [
            'google.com' => 'google', 'google.co.uk' => 'google',
            'google.de' => 'google', 'google.fr' => 'google',
            'google.ir' => 'google', 'google.co.in' => 'google',
            'bing.com' => 'bing', 'duckduckgo.com' => 'duckduckgo',
            'yandex.com' => 'yandex', 'yandex.ru' => 'yandex',
        ];
        foreach ($searchHosts as $knownHost => $source) {
            if ($host === $knownHost || str_ends_with($host, '.' . $knownHost)) {
                return ['source' => $source, 'medium' => 'organic'];
            }
        }
        return ['source' => 'referral', 'medium' => 'referral'];
    }
}

if (!function_exists('swaapin_capture_acquisition')) {
    /**
     * Lock at the first page request. Missing referrer remains unattributed:
     * browsers and privacy tools may suppress it, so "direct" is not proven.
     */
    function swaapin_capture_acquisition(array &$session, array $query, string $referrer, string $siteHost): void {
        if (isset($session['acquisition_first_touch_v1'])) {
            return;
        }
        // Existing sessions from before this release keep their original UTM.
        if (isset($session['acquisition_source']) || isset($session['acquisition_medium'])
            || isset($session['acquisition_campaign'])) {
            $session['acquisition_first_touch_v1'] = 1;
            return;
        }
        $source = swaapin_acquisition_label($query['utm_source'] ?? null);
        if ($source !== '') {
            $session['acquisition_source'] = $source;
            foreach (['utm_medium' => 'acquisition_medium', 'utm_campaign' => 'acquisition_campaign'] as $input => $output) {
                $value = swaapin_acquisition_label($query[$input] ?? null);
                if ($value !== '') {
                    $session[$output] = $value;
                }
            }
        } else {
            $observed = swaapin_acquisition_referrer($referrer, $siteHost);
            if ($observed !== null) {
                $session['acquisition_source'] = $observed['source'];
                $session['acquisition_medium'] = $observed['medium'];
            }
        }
        $session['acquisition_first_touch_v1'] = 1;
    }
}
