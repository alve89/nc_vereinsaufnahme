<?php

declare(strict_types=1);

/*
 * Minimal stand-ins for Nextcloud's template helpers, so templates can
 * be rendered in unit tests. Nextcloud's own functions win if loaded.
 */

if (!function_exists('p')) {
    function p($string): void {
        echo htmlspecialchars((string)$string, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

if (!function_exists('print_unescaped')) {
    function print_unescaped($string): void {
        echo $string;
    }
}

if (!function_exists('style')) {
    function style($app, $file): void {
    }
}

if (!function_exists('script')) {
    function script($app, $file): void {
    }
}
