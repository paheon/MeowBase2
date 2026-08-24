### Task 5: Wire `SocketQueueTransport`

**Files:**
- Modify: `meowbase/Queue/Transport/SocketQueueTransport.php`
- Modify: `tests/SocketQueueTransportTest.php` (or create `tests/SocketQueueApiKeyTest.php`)

**Interfaces:**
- Consumes: `QueueTransportApiKey`
- Produces: outbound protocol `envelope` sealed; inbound opened in `envelopeFromResult`
- Broker: unchanged pass-through

- [ ] **Step 1: Write failing test**

Prefer unit-level: if tests already spin a broker, add round-trip with `setApiKey` on client. If too heavy, test seal on dispatch payload via a test double — but prefer real client+broker like existing `SocketQueueTransportTest`.

Pattern:

```php
// start broker in process or reuse existing helper from SocketQueueTransportTest
$client = new SocketQueueTransport(['listen' => $listen, ...]);
$client->setApiKey('sock-secret');
$client->dispatch(...);
$got = $client->receive(...);
self::assertSame(...);
// second client wrong key → RuntimeException on receive
```

- [ ] **Step 2: Run test — expect FAIL**

Run: `vendor/bin/phpunit tests/SocketQueueTransportTest.php` (or new file)

- [ ] **Step 3: Implement**

1. `use QueueTransportApiKey;`
2. Before each send of `'envelope' => $envelope->toArray()`, use `sealEnvelopeArray($envelope->toArray())`.
3. In `envelopeFromResult`, `openEnvelopeArray($data)` before `createFromArray`.

Do **not** change broker decrypt logic.

- [ ] **Step 4: Run tests**

Run: `vendor/bin/phpunit tests/SocketQueueTransportTest.php tests/SocketQueueBrokerPersistenceTest.php tests/SocketQueueSnapshotTest.php`

Expected: PASS

- [ ] **Step 5: Commit (only if user asked)**

```bash
git add meowbase/Queue/Transport/SocketQueueTransport.php tests/SocketQueue*.php
git commit -m "feat(queue): encrypt SocketQueueTransport envelope data with apiKey"
```

---

