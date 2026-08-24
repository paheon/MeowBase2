### Task 4: Wire `AbstractKeyedQueueTransport`

**Files:**
- Modify: `meowbase/Queue/Transport/AbstractKeyedQueueTransport.php` (dispatch / nack / fail save paths + `recordToEnvelope`)
- Modify: `tests/KeyedQueueTransportTest.php`

**Interfaces:**
- Consumes: `QueueTransportApiKey`
- Produces: store records contain sealed `envelope.data` when key set; receive returns plaintext

**Decrypt-failure rule (Keyed):** In `recordToEnvelope`, if open fails, delete/fail the message id from the channel (use existing `fail` path if an envelope id is known from cleartext `envelope.id`, or delete pending/processing keys for that id) and rethrow via ErrorCtrl. Prefer: read cleartext `id` from array before open; on open failure call internal delete + write failed record with reason if possible, then `throwException`.

- [ ] **Step 1: Write the failing test**

Add to `tests/KeyedQueueTransportTest.php`:

```php
public function testApiKeyEncryptsStoredData(): void {
    $store = new InMemoryQueueKeyStore();
    $transport = new AbstractKeyedQueueTransport($store, 'test:apikey');
    $transport->setApiKey('keyed-secret');
    $id = '550e8400-e29b-41d4-a716-446655440020';
    $transport->dispatch(new QueueEnvelope($id, 't', 's', ['hidden' => true]));
    $got = $transport->receive(QueueTransportInterface::CHANNEL_REQUEST);
    self::assertNotNull($got);
    self::assertTrue($got->getDataValue('hidden'));
    // Optional: before receive, assert store record via msgKey "{prefix}:{channel}:msg:{id}"
    // e.g. $store->get('test:apikey:request:msg:' . $id) has data._enc === 'v1'
}

public function testApiKeyWrongKeyOnReceiveFails(): void {
    $store = new InMemoryQueueKeyStore();
    $a = new AbstractKeyedQueueTransport($store, 'test:apikey2');
    $a->setApiKey('right');
    $a->dispatch(new QueueEnvelope(
        '550e8400-e29b-41d4-a716-446655440021',
        't',
        's',
        ['hidden' => 1]
    ));
    $b = new AbstractKeyedQueueTransport($store, 'test:apikey2');
    $b->setApiKey('wrong');
    $this->expectException(\RuntimeException::class);
    $b->receive(QueueTransportInterface::CHANNEL_REQUEST);
}
```

Inspect `AbstractKeyedQueueTransport` private key helpers (`msgKey` etc.) so the wrong-key test only needs shared `$store` + same `$prefix` — **do not** invent key names; use two transport instances as above.

- [ ] **Step 2: Run test to verify it fails**

Run: `vendor/bin/phpunit tests/KeyedQueueTransportTest.php`

Expected: FAIL on new tests (no seal)

- [ ] **Step 3: Implement**

1. `use QueueTransportApiKey;`
2. Replace every `$envelope->toArray()` assigned into `'envelope' => ...` with `$this->sealEnvelopeArray($envelope->toArray())`.
3. In `recordToEnvelope`:

```php
$payload = $record['envelope'] ?? null;
if (!is_array($payload)) {
    return null;
}
try {
    $payload = $this->openEnvelopeArray($payload);
} catch (\Throwable $e) {
    // Optionally mark failed using cleartext id from $record['envelope']['id'] before open
    throw $e;
}
return QueueEnvelope::createFromArray($payload);
```

If `openEnvelopeArray` always throws via ErrorCtrl when `useException` true, the catch may only run when `useException` is false — still ensure `lastError` is set and return `null` only if that matches existing ErrorCtrl fallback style in this class. Prefer consistency: when open fails, do not return envelope; move message to failed if id available.

- [ ] **Step 4: Run tests**

Run: `vendor/bin/phpunit tests/KeyedQueueTransportTest.php tests/ApcuQueueTransportTest.php tests/MemcachedQueueTransportTest.php tests/RedisQueueTransportTest.php`

Expected: PASS or skip on missing extensions (existing behavior)

- [ ] **Step 5: Commit (only if user asked)**

```bash
git add meowbase/Queue/Transport/AbstractKeyedQueueTransport.php tests/KeyedQueueTransportTest.php
git commit -m "feat(queue): encrypt keyed transport envelope data with apiKey"
```

---

