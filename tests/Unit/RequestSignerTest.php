<?php

namespace Tests\Unit;

use App\Services\OnlyFans\RequestSigner;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RequestSignerTest extends TestCase
{
    /**
     * Signatures captured from the real web client on 2026-12-08.
     */
    public static function capturedSignatures(): array
    {
        return [
            ['/api2/v2/users/madison420ivy', 1796756817519, '69351:5326db54a138ab6a1b612b9403bf0adb96b3331f:832:6b183a22'],
            ['/api2/v2/users/madison420ivy', 1796760540253, '69351:b69b27c570556c10c1c2ce4206ebe5190db873e9:8d7:6b183a22'],
            ['/api2/v2/users/me', 1796760539338, '69351:1f213624b1816478e306dcaad4bb178e054fa38f:82e:6b183a22'],
        ];
    }

    #[DataProvider('capturedSignatures')]
    public function test_it_matches_signatures_from_the_real_client(string $path, int $time, string $expected): void
    {
        $this->assertSame($expected, (new RequestSigner)->sign($path, $time));
    }
}
