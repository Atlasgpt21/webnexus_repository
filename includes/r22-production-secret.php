<?php
declare(strict_types=1);

final class WnR22ProductionSecret
{
    public static function read(): ?string
    {
        $env = getenv('WN_REVOLUT_PRODUCTION_SECRET_KEY');
        if ($env !== false && $env !== '') {
            return self::validate($env);
        }

        $root = realpath(dirname(__DIR__));
        if ($root === false || basename(dirname($root)) !== 'public_html') return null;
        $publicHtml = dirname($root);
        $directory = realpath(dirname($publicHtml).'/webnexus_private/revolut');
        if ($directory === false) return null;
        $publicPrefix = $publicHtml.DIRECTORY_SEPARATOR;
        if ($directory === $publicHtml || str_starts_with($directory, $publicPrefix)) {
            error_log('WN Revolut production credential directory must be outside public_html.');
            return null;
        }
        $file = realpath($directory.'/production-secret.php');
        if ($file === false) return null;
        if (dirname($file) !== $directory || !is_file($file) || !is_readable($file)) {
            error_log('WN Revolut production credential file is not a readable private file.');
            return null;
        }
        try {
            $settings = require $file;
        } catch (Throwable $e) {
            error_log('WN Revolut production credential file could not be loaded: '.get_class($e));
            return null;
        }
        return self::validate(is_array($settings) ? ($settings['production_secret_key'] ?? null) : null);
    }

    private static function validate(mixed $value): ?string
    {
        if (is_string($value) && preg_match('/^sk_[A-Za-z0-9_-]{20,}$/D', $value)) return $value;
        error_log('WN Revolut production credential format is invalid; credential not loaded.');
        return null;
    }
}
