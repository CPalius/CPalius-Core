<?php

declare(strict_types=1);

namespace App\Tests\Unit\Core\SystemUpdate;

use App\Core\Version\Service\ReleaseSigner;
use App\Core\Version\Service\ReleaseVerifier;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ReleaseSigner::class)]
#[CoversClass(ReleaseVerifier::class)]
final class ReleasePatchSignatureTest extends TestCase
{
    public function testThePatchIsBoundToTheReleaseItProducesAndTheOrderOfRemovedFilesDoesNotMatter(): void
    {
        $patch = ['base' => '2.7.2', 'zip' => 'https://x/p.zip', 'sha256' => str_repeat('A', 64), 'removed' => ['b.php', 'a.php']];

        self::assertSame(
            ReleaseSigner::canonicalPatch('2.7.3', $patch),
            ReleaseSigner::canonicalPatch('2.7.3', ['removed' => ['a.php', 'b.php']] + $patch),
        );
        self::assertNotSame(ReleaseSigner::canonicalPatch('2.7.3', $patch), ReleaseSigner::canonicalPatch('2.7.4', $patch));
        self::assertNotSame(ReleaseSigner::canonicalPatch('2.7.3', $patch), ReleaseSigner::canonicalPatch('2.7.3', ['base' => '2.7.1'] + $patch));
    }

    public function testAPatchWithoutAValidSignatureIsNotTrusted(): void
    {
        $verifier = new ReleaseVerifier();
        $patch = ['base' => '2.7.2', 'zip' => 'https://x/p.zip', 'sha256' => str_repeat('a', 64), 'removed' => []];

        self::assertFalse($verifier->patchIsValid(['version' => '2.7.3']));
        self::assertFalse($verifier->patchIsValid(['version' => '2.7.3', 'patch' => $patch]));
        self::assertFalse($verifier->patchIsValid(['version' => '2.7.3', 'patch' => $patch + ['signature' => base64_encode(str_repeat('x', 64))]]));
    }

    public function testASignedPatchSurvivesAndAnEditedOneDoesNot(): void
    {
        $pair = sodium_crypto_sign_keypair();
        $secret = base64_encode(sodium_crypto_sign_secretkey($pair));
        $manifest = ['version' => '2.7.3', 'patch' => ['base' => '2.7.2', 'zip' => 'https://x/p.zip', 'sha256' => str_repeat('a', 64), 'removed' => ['old.php']]];

        $signed = (new ReleaseSigner())->sign($manifest, $secret);
        $signature = base64_decode($signed['patch']['signature'], true);
        $public = sodium_crypto_sign_publickey($pair);

        self::assertTrue(sodium_crypto_sign_verify_detached($signature, ReleaseSigner::canonicalPatch('2.7.3', $signed['patch']), $public));

        $tampered = $signed['patch'];
        $tampered['removed'][] = 'index.php';
        self::assertFalse(sodium_crypto_sign_verify_detached($signature, ReleaseSigner::canonicalPatch('2.7.3', $tampered), $public));
    }
}
