<?php

namespace Tests\Unit;

use App\Support\EnvWriter;
use PHPUnit\Framework\TestCase;

class EnvWriterTest extends TestCase
{
    public function test_updates_existing_keys_and_appends_new_ones(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'env');
        file_put_contents($file, "APP_NAME=Laravel\n# MAIL_HOST=old\nDB_PASSWORD=\n");

        (new EnvWriter($file))->set([
            'APP_NAME' => 'Bóveda Mi Empresa',
            'MAIL_HOST' => 'smtp.hostinger.com',
            'DB_PASSWORD' => 'p@ss "con" $signo',
            'APP_DEBUG' => false,
            'NUEVA' => 'x',
        ]);

        $out = file_get_contents($file);
        $this->assertStringContainsString('APP_NAME="Bóveda Mi Empresa"', $out);
        $this->assertStringContainsString('MAIL_HOST=smtp.hostinger.com', $out);
        $this->assertStringContainsString('DB_PASSWORD="p@ss \"con\" $signo"', $out);
        $this->assertStringContainsString('APP_DEBUG=false', $out);
        $this->assertStringContainsString("NUEVA=x\n", $out);
        $this->assertSame(1, substr_count($out, 'MAIL_HOST'));
        unlink($file);
    }
}
