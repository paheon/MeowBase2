### Task 3: Wire `FileQueueTransport`

**Files:**
- Modify: `meowbase/Queue/Transport/FileQueueTransport.php`
- Create: `tests/FileQueueApiKeyTest.php`

**Interfaces:**
- Consumes: `QueueTransportApiKey`
- Produces: File JSON on disk has encrypted `data` when `apiKey` set; `receive` returns plaintext `data` or fails without delivering `_enc`

**Decrypt-failure rule (File):** After a file is moved to `processing`, if `openEnvelopeArray` fails, move the JSON file into `failed-<channel>/`, set `lastError`, then `throwException` (do not return the envelope to callers).

- [ ] **Step 1: Write the failing test**

```php
<?php
declare(strict_types=1);

use Paheon\MeowBase2\Queue\QueueEnvelope;
use Paheon\MeowBase2\Queue\Transport\FileQueueTransport;
use Paheon\MeowBase2\Queue\Transport\QueueTransportInterface;
use PHPUnit\Framework\TestCase;

final class FileQueueApiKeyTest extends TestCase {

    private string $tempDir;

    protected function setUp(): void {
        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'meow-q-apikey-' . uniqid('', true);
        mkdir($this->tempDir, 0775, true);
    }

    protected function tearDown(): void {
        // recursively delete $this->tempDir (same pattern as QueueTest)
    }

    public function testRoundTripWithApiKey(): void {
        $t = new FileQueueTransport($this->tempDir);
        $t->init();
        $t->setApiKey('file-secret');
        $id = '550e8400-e29b-41d4-a716-446655440010';
        $t->dispatch(new QueueEnvelope($id, 't', 's', ['secret' => 'payload']));
        $got = $t->receive(QueueTransportInterface::CHANNEL_REQUEST);
        self::assertNotNull($got);
        self::assertSame('payload', $got->getDataValue('secret'));
        $raw = json_decode(
            (string)file_get_contents(
                $this->tempDir . '/processing-request/' . $id . '.json'
            ),
            true
        );
        self::assertIsArray($raw);
        self::assertSame('v1', $raw['data']['_enc'] ?? null);
    }

    public function testHardCutPreventsReceive(): void {
        $t = new FileQueueTransport($this->tempDir);
        $t->init();
        $t->setApiKey('old');
        $t->dispatch(new QueueEnvelope(
            '550e8400-e29b-41d4-a716-446655440011',
            't',
            's',
            ['x' => 1]
        ));
        $t->setApiKey('new');
        $this->expectException(\RuntimeException::class);
        $t->receive(QueueTransportInterface::CHANNEL_REQUEST);
    }
}
```

Implement `tearDown` by copying the recursive delete helper from `tests/QueueTest.php`.

- [ ] **Step 2: Run test to verify it fails**

Run: `vendor/bin/phpunit tests/FileQueueApiKeyTest.php`

Expected: FAIL (no encryption / methods missing or plaintext on disk)

- [ ] **Step 3: Wire File transport**

1. `use QueueTransportApiKey;` on the class.
2. Change `writeJson` to seal the array before encoding:

```php
private function writeJson(string $path, QueueEnvelope $envelope): void {
    $payload = $this->sealEnvelopeArray($envelope->toArray());
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    // existing tmp + rename logic; on json_encode false use ErrorCtrl
}
```

3. On `receive` / `receiveById` / any path that `createFromArray($this->readJson(...))`, open first:

```php
private function loadEnvelopeFromPath(string $path, string $channel): QueueEnvelope {
    $arr = $this->readJson($path);
    try {
        $arr = $this->openEnvelopeArray($arr);
    } catch (\Throwable $e) {
        $id = basename($path, '.json');
        $failed = $this->dir('failed', $channel) . DIRECTORY_SEPARATOR . $id . '.json';
        @rename($path, $failed);
        throw $e; // already ErrorCtrl-thrown from openEnvelopeArray when useException true
    }
    $envelope = QueueEnvelope::createFromArray($arr);
    if ($envelope === null) {
        $this->exceptionClass = RuntimeException::class;
        $this->lastError = 'Invalid queue envelope at ' . $path;
        $this->throwException($this->lastError);
    }
    return $envelope;
}
```

Use `loadEnvelopeFromPath` everywhere File currently does `createFromArray($this->readJson(...))`.

Ensure `nack`/`fail` that rewrite JSON also call `writeJson` (already sealed via writeJson).

- [ ] **Step 4: Run tests**

Run: `vendor/bin/phpunit tests/FileQueueApiKeyTest.php tests/QueueTest.php`

Expected: PASS (existing File tests still pass with empty default key)

- [ ] **Step 5: Commit (only if user asked)**

```bash
git add meowbase/Queue/Transport/FileQueueTransport.php tests/FileQueueApiKeyTest.php
git commit -m "feat(queue): encrypt FileQueueTransport envelope data with apiKey"
```

---

