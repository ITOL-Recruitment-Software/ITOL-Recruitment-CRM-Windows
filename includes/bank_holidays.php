<?php
/**
 * UK bank holidays (England & Wales).
 *
 * Reads the official list from GOV.UK (https://www.gov.uk/bank-holidays.json),
 * cached for a day in the system temp folder. If GOV.UK can't be reached, the
 * built-in list below is used, so the dashboard and Calendar never break.
 *
 *   crm_bank_holidays()            ['Y-m-d' => 'Name', ...] sorted by date
 *   crm_upcoming_bank_holidays(5)  the next N from today
 */

if (!function_exists('crm_bank_holidays')) {

    function crm_bank_holidays_fallback(): array
    {
        return [
            '2026-01-01' => "New Year's Day",
            '2026-04-03' => 'Good Friday',
            '2026-04-06' => 'Easter Monday',
            '2026-05-04' => 'Early May bank holiday',
            '2026-05-25' => 'Spring bank holiday',
            '2026-08-31' => 'Summer bank holiday',
            '2026-12-25' => 'Christmas Day',
            '2026-12-28' => 'Boxing Day (substitute)',
            '2027-01-01' => "New Year's Day",
            '2027-03-26' => 'Good Friday',
            '2027-03-29' => 'Easter Monday',
            '2027-05-03' => 'Early May bank holiday',
            '2027-05-31' => 'Spring bank holiday',
            '2027-08-30' => 'Summer bank holiday',
            '2027-12-27' => 'Christmas Day (substitute)',
            '2027-12-28' => 'Boxing Day (substitute)',
        ];
    }

    /** Turns GOV.UK's JSON into ['Y-m-d' => name]. Returns [] if it isn't the expected shape. */
    function crm_bank_holidays_parse(string $json): array
    {
        $data = json_decode($json, true);
        $events = $data['england-and-wales']['events'] ?? null;
        if (!is_array($events)) {
            return [];
        }
        $out = [];
        foreach ($events as $e) {
            $date = (string) ($e['date'] ?? '');
            $title = trim((string) ($e['title'] ?? ''));
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) && $title !== '') {
                $out[$date] = $title;
            }
        }
        ksort($out);
        return $out;
    }

    function crm_bank_holidays(): array
    {
        static $list = null;
        if ($list !== null) {
            return $list;
        }

        $dir = sys_get_temp_dir() . '/abs_dash_cache';
        $file = $dir . '/bank_holidays.json';
        if (is_file($file) && (time() - (int) filemtime($file)) < 86400) {
            // A fresh but empty file means GOV.UK failed recently: don't retry yet
            $list = crm_bank_holidays_parse((string) @file_get_contents($file)) ?: crm_bank_holidays_fallback();
            return $list;
        }

        $raw = null;
        if (function_exists('curl_init')) {
            $ch = curl_init('https://www.gov.uk/bank-holidays.json');
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 3,
                CURLOPT_CONNECTTIMEOUT => 2,
                CURLOPT_USERAGENT => 'ITOL-CRM/1.0',
            ]);
            $body = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($code === 200 && is_string($body)) {
                $raw = $body;
            }
        }

        $parsed = $raw !== null ? crm_bank_holidays_parse($raw) : [];
        if ($parsed) {
            if (!is_dir($dir)) {
                @mkdir($dir, 0755, true);
            }
            @file_put_contents($file, $raw, LOCK_EX);
            $list = $parsed;
        } elseif (is_file($file) && ($stale = crm_bank_holidays_parse((string) @file_get_contents($file)))) {
            $list = $stale; // an old copy is better than the built-in list
            @touch($file, time() - 86400 + 3600); // retry in an hour
        } else {
            // Remember the failure for an hour rather than retrying on every page load
            if (!is_dir($dir)) {
                @mkdir($dir, 0755, true);
            }
            if (!is_file($file)) {
                @file_put_contents($file, '');
            }
            @touch($file, time() - 86400 + 3600);
            $list = crm_bank_holidays_fallback();
        }
        return $list;
    }

    function crm_upcoming_bank_holidays(int $limit = 5, ?string $from = null): array
    {
        $from = $from ?? date('Y-m-d');
        $out = [];
        foreach (crm_bank_holidays() as $ymd => $name) {
            if ($ymd >= $from) {
                $out[$ymd] = $name;
                if (count($out) >= $limit) {
                    break;
                }
            }
        }
        return $out;
    }
}
