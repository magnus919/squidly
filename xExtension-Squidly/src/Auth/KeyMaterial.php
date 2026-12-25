<?php
declare(strict_types=1);
namespace Squidly\Auth;

use Defuse\Crypto\Key;
final readonly class KeyMaterial {
    public function __construct(public string $privateKeyPath, public Key $encryptionKey) {}
    /** Explicit installer/admin setup only; refuse unknown or partial existing material. */
    public static function initialize(string $dir): void {
        $old=umask(0077);
        try {
            if (!is_dir($dir) && !mkdir($dir,0700,true)) throw new \RuntimeException('Unable to create private data directory.');
            self::assertPrivateDirectory($dir);
            $lock=fopen($dir.'/.init.lock','c');
            if (!$lock || !flock($lock,LOCK_EX)) throw new \RuntimeException('Unable to lock OAuth initialization.');
            try {
                $private=$dir.'/issuer.key'; $encryption=$dir.'/encryption.key';
                if (file_exists($private) && file_exists($encryption)) { self::load($dir); return; }
                if (file_exists($private) || file_exists($encryption) || is_link($private) || is_link($encryption)) throw new \RuntimeException('Partial OAuth key state; restore from backup.');
                $key=openssl_pkey_new(['private_key_bits'=>2048,'private_key_type'=>OPENSSL_KEYTYPE_RSA]);
                if ($key===false || !openssl_pkey_export($key,$pem)) throw new \RuntimeException('Unable to create OAuth key.');
                foreach ([$private=>$pem,$encryption=>Key::createNewRandomKey()->saveToAsciiSafeString()] as $path=>$bytes) {
                    $h=fopen($path,'xb');
                    if (!$h || fwrite($h,$bytes)!==strlen($bytes)) throw new \RuntimeException('Unable to persist OAuth key.');
                    fclose($h); chmod($path,0600);
                }
            } finally { flock($lock,LOCK_UN); fclose($lock); }
        } finally { umask($old); }
    }
    private static function assertPrivateDirectory(string $dir): void {
        if (!is_dir($dir) || is_link($dir) || (fileperms($dir)&0077)!==0) throw new \RuntimeException('OAuth key storage is not private.');
    }
    public static function load(string $dir): self {
        self::assertPrivateDirectory($dir);
        $private=$dir.'/issuer.key'; $encryption=$dir.'/encryption.key';
        foreach ([$private,$encryption] as $path) {
            if (!is_file($path)||is_link($path)||(fileperms($path)&0077)!==0) throw new \RuntimeException('OAuth key is missing or not private.');
        }
        return new self($private,Key::loadFromAsciiSafeString(file_get_contents($encryption)));
    }
}
