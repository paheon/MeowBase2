### Task 1: `QueueEnvelopeCrypto`

**Files:**
- Create: `meowbase/Queue/QueueEnvelopeCrypto.php`
- Test: `tests/QueueEnvelopeCryptoTest.php`

**Interfaces:**
- Consumes: OpenSSL `openssl_encrypt` / `openssl_decrypt` with `aes-256-gcm`
- Produces:
  - `QueueEnvelopeCrypto::seal(array $data, string $apiKey): array`
  - `QueueEnvelopeCrypto::open(array $data, string $apiKey): array`
  - `QueueEnvelopeCrypto::isEncrypted(array $data): bool`
  - Throws `\RuntimeException` on open failure (transports map to ErrorCtrl)

- [ ] **Step 1: Write the failing test**

Create `tests/QueueEnvelopeCryptoTest.php`:

```php
<?php
declare(strict_types=1);

use Paheon\MeowBase2\Queue\QueueEnvelopeCrypto;
use PHPUnit\Framework\TestCase;

final class QueueEnvelopeCryptoTest extends TestCase {

    public function testEmptyKeySealIsNoOp(): void {
        $data = ['a' => 1, 'b' => 'x'];
        self::assertSame($data, QueueEnvelopeCrypto::seal($data, ''));
        self::assertSame($data, QueueEnvelopeCrypto::open($data, ''));
    }

    public function testSealOpenRoundTrip(): void {
        $data = ['path' => '/tmp/a', 'n' => 2];
        $sealed = QueueEnvelopeCrypto::seal($data, 'secret-key');
        self::assertTrue(QueueEnvelopeCrypto::isEncrypted($sealed));
        self::assertSame('v1', $sealed['_enc']);
        self::assertSame($data, QueueEnvelopeCrypto::open($sealed, 'secret-key'));
    }

    public function testWrongKeyFails(): void {
        $sealed = QueueEnvelopeCrypto::seal(['x' => 1], 'key-a');
        $this->expectException(\RuntimeException::class);
        QueueEnvelopeCrypto::open($sealed, 'key-b');
    }

    public function testCiphertextWithEmptyKeyFails(): void {
        $sealed = QueueEnvelopeCrypto::seal(['x' => 1], 'key-a');
        $this->expectException(\RuntimeException::class);
        QueueEnvelopeCrypto::open($sealed, '');
    }

    public function testPlaintextWithActiveKeyFails(): void {
        $this->expectException(\RuntimeException::class);
        QueueEnvelopeCrypto::open(['x' => 1], 'key-a');
    }

    public function testHardCutAfterKeyChange(): void {
        $sealed = QueueEnvelopeCrypto::seal(['x' => 1], 'old');
        $this->expectException(\RuntimeException::class);
        QueueEnvelopeCrypto::open($sealed, 'new');
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `vendor/bin/phpunit tests/QueueEnvelopeCryptoTest.php`

Expected: FAIL (class not found)

- [ ] **Step 3: Write minimal implementation**

Create `meowbase/Queue/QueueEnvelopeCrypto.php`:

```php
<?php
declare(strict_types=1);

namespace Paheon\MeowBase2\Queue;

use RuntimeException;

final class QueueEnvelopeCrypto {

    public static function isEncrypted(array $data): bool {
        return isset($data['_enc']) && $data['_enc'] === 'v1';
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public static function seal(array $data, string $apiKey): array {
        $apiKey = trim($apiKey);
        if ($apiKey === '') {
            return $data;
        }
        $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $key = hash('sha256', $apiKey, true);
        $iv = random_bytes(12);
        $tag = '';
        $ct = openssl_encrypt($json, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
        if ($ct === false || $tag === '') {
            throw new RuntimeException('Queue envelope data seal failed');
        }

        return [
            '_enc' => 'v1',
            'iv' => base64_encode($iv),
            'tag' => base64_encode($tag),
            'ct' => base64_encode($ct),
        ];
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public static function open(array $data, string $apiKey): array {
        $apiKey = trim($apiKey);
        $encrypted = self::isEncrypted($data);

        if ($apiKey === '') {
            if ($encrypted) {
                throw new RuntimeException('Encrypted queue envelope data requires apiKey');
            }
            return $data;
        }

        if (!$encrypted) {
            throw new RuntimeException('Queue envelope data is not encrypted but apiKey is set');
        }

        $iv = base64_decode((string)($data['iv'] ?? ''), true);
        $tag = base64_decode((string)($data['tag'] ?? ''), true);
        $ct = base64_decode((string)($data['ct'] ?? ''), true);
        if ($iv === false || $tag === false || $ct === false || strlen($iv) !== 12) {
            throw new RuntimeException('Invalid encrypted queue envelope data');
        }

        $key = hash('sha256', $apiKey, true);
        $json = openssl_decrypt($ct, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
        if ($json === false) {
            throw new RuntimeException('Queue envelope data open failed');
        }
        $plain = json_decode($json, true);
        if (!is_array($plain)) {
            throw new RuntimeException('Decrypted queue envelope data is not an array');
        }

        return $plain;
    }
}
```

- [ ] **Step 4: Run tests and verify they pass**

Run: `vendor/bin/phpunit tests/QueueEnvelopeCryptoTest.php`

Expected: PASS

- [ ] **Step 5: Commit (only if user asked)**

```bash
git add meowbase/Queue/QueueEnvelopeCrypto.php tests/QueueEnvelopeCryptoTest.php
git commit -m "feat(queue): add QueueEnvelopeCrypto for payload seal/open"
```

---

