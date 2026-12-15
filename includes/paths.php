<?php

declare(strict_types=1);

/**
 * Optional helper for templates. Prefer CRM_* constants from config.php.
 * Include after config.php if needed.
 */

if (!defined('CRM_ASSETS_URL')) {
    require_once dirname(__DIR__) . '/config/config.php';
}

function crm_asset(string $path): string
{
    return rtrim(CRM_ASSETS_URL, '/') . '/' . ltrim($path, '/');
}

function crm_page(string $page): string
{
    return rtrim(CRM_PAGES_URL, '/') . '/' . ltrim($page, '/');
}

function crm_action(string $action): string
{
    return rtrim(CRM_ACTIONS_URL, '/') . '/' . ltrim($action, '/');
}
