<?php
declare(strict_types=1);
/** Private, fail-closed Sandbox receiver switch. No payment processing. */
final class WnRevolutSandboxReceiverSwitch {
    public static function privateDir(): ?string {
        $root=realpath(dirname(__DIR__));
        if (!$root || basename(dirname($root))!=='public_html') return null;
        $dir=realpath(dirname(dirname($root)).'/webnexus_private/revolut');
        return $dir && is_dir($dir) ? $dir : null;
    }
    public static function enabled(): bool {
        if (getenv('WN_REVOLUT_SANDBOX_WEBHOOK_RECEIVER_ENABLED')==='1') return true;
        $dir=self::privateDir();
        if ($dir===null) return false;
        $file=realpath($dir.'/sandbox-receiver-switch.php');
        if (!$file || dirname($file)!==$dir || !is_readable($file)) return false;
        $data=require $file;
        return is_array($data) && ($data['enabled']??false)===true;
    }
    public static function setEnabled(bool $enabled): bool {
        if (getenv('WN_REVOLUT_SANDBOX_WEBHOOK_RECEIVER_ENABLED')==='1') return false;
        $dir=self::privateDir();
        if ($dir===null || !is_writable($dir)) return false;
        $target=$dir.'/sandbox-receiver-switch.php';
        if (is_link($target)) return false;
        $temp=tempnam($dir,'.r2g3-');
        if (!$temp) return false;
        $data="<?php\nreturn ".var_export(['enabled'=>$enabled],true).";\n";
        $ok=@file_put_contents($temp,$data,LOCK_EX)===strlen($data);
        @chmod($temp,0600);
        if (!$ok || !@rename($temp,$target)) { @unlink($temp); return false; }
        return true;
    }
}
