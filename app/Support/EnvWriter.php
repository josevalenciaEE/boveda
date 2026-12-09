<?php

namespace App\Support;

/** Escribe o actualiza variables en el archivo .env sin tocar el resto. */
final class EnvWriter
{
    public function __construct(private string $path) {}

    public function set(array $values): void
    {
        $content = is_file($this->path) ? file_get_contents($this->path) : '';

        foreach ($values as $key => $value) {
            $line = $key.'='.self::quote($value);
            $pattern = '/^#?\s*'.preg_quote($key, '/').'=.*$/m';
            $content = preg_match($pattern, $content)
                ? preg_replace($pattern, str_replace(['\\', '$'], ['\\\\', '\\$'], $line), $content, 1)
                : rtrim($content, "\n")."\n".$line."\n";
        }

        file_put_contents($this->path, $content);
    }

    public static function quote(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        $value = (string) $value;

        return preg_match('/^[A-Za-z0-9_.:\/@+-]*$/', $value) ? $value : '"'.addcslashes($value, '"\\').'"';
    }
}
