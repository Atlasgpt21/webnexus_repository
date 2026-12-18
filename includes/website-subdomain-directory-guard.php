<?php
declare(strict_types=1);

interface WnWebsiteSubdomainDirectoryGuard
{
    public function prepare(string $parent, string $slug): void;
    public function verify(string $parent, string $slug): void;
}

final class WnWebsiteSubdomainFilesystemGuard implements WnWebsiteSubdomainDirectoryGuard
{
    private function requireSafePermissions(string $path): void
    {
        if (DIRECTORY_SEPARATOR === '\\') return;
        clearstatcache(true, $path);
        $permissions = fileperms($path);
        if ($permissions === false || ($permissions & 0022) !== 0) {
            throw new RuntimeException('Τα δικαιώματα φακέλου ή προστασίας χρειάζονται έλεγχο.');
        }
    }

    private function paths(string $parent, string $slug): array
    {
        if ($slug === '' || wn_website_validate_requested_subdomain($slug) !== $slug) {
            throw new InvalidArgumentException('Μη έγκυρο subdomain.');
        }
        $resolved = realpath($parent);
        if ($resolved === false || !is_dir($resolved) || is_link($parent)
            || rtrim($resolved, DIRECTORY_SEPARATOR) !== rtrim($parent, DIRECTORY_SEPARATOR)) {
            throw new RuntimeException('Ο γονικός φάκελος subdomains δεν είναι διαθέσιμος ή χρειάζεται έλεγχο.');
        }
        $this->requireSafePermissions($resolved);
        $directory = $resolved . DIRECTORY_SEPARATOR . $slug;
        $rule = "RewriteEngine On\nRewriteCond %{HTTP_HOST} !^"
            . preg_quote($slug . '.webnexus.gr', '/') . "(:[0-9]+)?$ [NC]\nRewriteRule ^ - [F,L]\n";
        return [$directory, $rule];
    }

    public function prepare(string $parent, string $slug): void
    {
        [$directory, $rule] = $this->paths($parent, $slug);
        if (file_exists($directory) || is_link($directory) || !@mkdir($directory, 0755)) {
            throw new RuntimeException('Ο φάκελος υπάρχει ήδη ή δεν μπορεί να δημιουργηθεί. Απαιτείται έλεγχος.');
        }
        $file = @fopen($directory . DIRECTORY_SEPARATOR . '.htaccess', 'x');
        if ($file === false) throw new RuntimeException('Η προστασία φακέλου δεν δημιουργήθηκε. Απαιτείται έλεγχος.');
        try {
            if (fwrite($file, $rule) !== strlen($rule) || !fflush($file)) {
                throw new RuntimeException('Η προστασία φακέλου δεν αποθηκεύτηκε. Απαιτείται έλεγχος.');
            }
            if (DIRECTORY_SEPARATOR !== '\\' && !chmod($directory . DIRECTORY_SEPARATOR . '.htaccess', 0644)) {
                throw new RuntimeException('Τα δικαιώματα προστασίας δεν ορίστηκαν. Απαιτείται έλεγχος.');
            }
        } finally {
            fclose($file);
        }
        $this->verify($parent, $slug);
    }

    public function verify(string $parent, string $slug): void
    {
        [$directory, $rule] = $this->paths($parent, $slug);
        $guard = $directory . DIRECTORY_SEPARATOR . '.htaccess';
        if (is_link($directory) || realpath($directory) !== $directory
            || is_link($guard) || !is_file($guard) || !is_readable($guard)) {
            throw new RuntimeException('Η προστασία φακέλου δεν επιβεβαιώθηκε.');
        }
        $this->requireSafePermissions($directory);
        $this->requireSafePermissions($guard);
        $contents = file_get_contents($guard);
        if ($contents === false || !hash_equals($rule, $contents)) {
            throw new RuntimeException('Η προστασία φακέλου έχει αλλάξει. Απαιτείται έλεγχος.');
        }
    }
}
