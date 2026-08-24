### Task 2: `QueueTransportApiKey` trait

**Files:**
- Create: `meowbase/Queue/Transport/QueueTransportApiKey.php`
- Test: extend `tests/QueueEnvelopeCryptoTest.php` **or** add a tiny trait test via anonymous transport in `tests/QueueTransportApiKeyTest.php`

**Interfaces:**
- Consumes: `QueueEnvelopeCrypto::{seal,open}`, host class must use `ErrorCtrl` (`lastError`, `exceptionClass`, `throwException`)
- Produces:
  - `getApiKey(): string`
  - `setApiKey(string $apiKey): void`
  - `protected function sealEnvelopeArray(array $envelopeArray): array`
  - `protected function openEnvelopeArray(array $envelopeArray): array`

- [ ] **Step 1: Write the failing test**

Create `tests/QueueTransportApiKeyTest.php` using a minimal stub:

```php
<?php
declare(strict_types=1);

use Paheon\MeowBase2\Queue\Transport\QueueTransportApiKey;
use Paheon\MeowBase2\Trait\ErrorCtrl;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class QueueTransportApiKeyTest extends TestCase {

    public function testSetGetAndSealOpenViaTrait(): void {
        $t = new class {
            use ErrorCtrl;
            use QueueTransportApiKey;
            public function __construct() {
                $this->exceptionClass = RuntimeException::class;
                $this->useException = true;
            }
            public function roundTrip(array $env): array {
                return $this->openEnvelopeArray($this->sealEnvelopeArray($env));
            }
        };
        $t->setApiKey('k1');
        self::assertSame('k1', $t->getApiKey());
        $env = [
            'id' => '550e8400-e29b-41d4-a716-446655440000',
            'type' => 't',
            'service' => 's',
            'data' => ['n' => 9],
            'stamps' => [],
        ];
        $out = $t->roundTrip($env);
        self::assertSame(['n' => 9], $out['data']);
        self::assertSame('t', $out['type']);
    }

    public function testOpenWrongKeyThrows(): void {
        $t = new class {
            use ErrorCtrl;
            use QueueTransportApiKey;
            public function __construct() {
                $this->exceptionClass = RuntimeException::class;
                $this->useException = true;
            }
            public function sealPublic(array $env): array { return $this->sealEnvelopeArray($env); }
            public function openPublic(array $env): array { return $this->openEnvelopeArray($env); }
        };
        $t->setApiKey('a');
        $sealed = $t->sealPublic([
            'id' => '550e8400-e29b-41d4-a716-446655440000',
            'type' => 't',
            'service' => 's',
            'data' => ['n' => 1],
            'stamps' => [],
        ]);
        $t->setApiKey('b');
        $this->expectException(RuntimeException::class);
        $t->openPublic($sealed);
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `vendor/bin/phpunit tests/QueueTransportApiKeyTest.php`

Expected: FAIL (trait not found)

- [ ] **Step 3: Write minimal implementation**

Create `meowbase/Queue/Transport/QueueTransportApiKey.php`:

```php
<?php
declare(strict_types=1);

namespace Paheon\MeowBase2\Queue\Transport;

use Paheon\MeowBase2\Queue\QueueEnvelopeCrypto;
use RuntimeException;

trait QueueTransportApiKey {

    protected string $apiKey = '';

    public function getApiKey(): string {
        return $this->apiKey;
    }

    public function setApiKey(string $apiKey): void {
        $this->apiKey = trim($apiKey);
    }

    /**
     * @param array<string, mixed> $envelopeArray
     * @return array<string, mixed>
     */
    protected function sealEnvelopeArray(array $envelopeArray): array {
        $data = $envelopeArray['data'] ?? [];
        if (!is_array($data)) {
            $data = [];
        }
        $envelopeArray['data'] = QueueEnvelopeCrypto::seal($data, $this->apiKey);

        return $envelopeArray;
    }

    /**
     * @param array<string, mixed> $envelopeArray
     * @return array<string, mixed>
     */
    protected function openEnvelopeArray(array $envelopeArray): array {
        $data = $envelopeArray['data'] ?? [];
        if (!is_array($data)) {
            $this->exceptionClass = RuntimeException::class;
            $this->lastError = 'Queue envelope data must be an array';
            $this->throwException($this->lastError);
        }
        try {
            $envelopeArray['data'] = QueueEnvelopeCrypto::open($data, $this->apiKey);
        } catch (RuntimeException $e) {
            $this->exceptionClass = RuntimeException::class;
            $this->lastError = $e->getMessage();
            $this->throwException($this->lastError);
        }

        return $envelopeArray;
    }
}
```

Note: host classes already `use ErrorCtrl`; trait relies on those properties/methods existing.

- [ ] **Step 4: Run tests**

Run: `vendor/bin/phpunit tests/QueueTransportApiKeyTest.php tests/QueueEnvelopeCryptoTest.php`

Expected: PASS

- [ ] **Step 5: Commit (only if user asked)**

```bash
git add meowbase/Queue/Transport/QueueTransportApiKey.php tests/QueueTransportApiKeyTest.php
git commit -m "feat(queue): add QueueTransportApiKey trait"
```

---

