### Task 6: Factory + Config defaults

**Files:**
- Modify: `meowbase/Queue/QueueFactory.php` (`createTransport`)
- Modify: `meowbase-data/config/Queue/000-Queue.php`
- Modify: `tests/QueueFactoryTransportTest.php`

**Interfaces:**
- Consumes: transport `setApiKey(string): void` when present
- Produces: factory-created shared transports initialized with config `apiKey`

- [ ] **Step 1: Write failing test**

```php
public function testFactoryAppliesFileApiKey(): void {
    $dir = sys_get_temp_dir() . '/meow-q-factory-key-' . uniqid('', true);
    mkdir($dir, 0775, true);
    $transport = QueueFactory::createTransport([
        'driver' => QueueFactory::DRIVER_FILE,
        'driverList' => [
            QueueFactory::DRIVER_FILE => [
                'path' => $dir,
                'apiKey' => 'from-config',
            ],
        ],
    ]);
    self::assertSame('from-config', $transport->getApiKey());
}
```

- [ ] **Step 2: Run — expect FAIL** (`getApiKey` missing or empty)

- [ ] **Step 3: Implement factory + config**

In `QueueFactory::createTransport`, after `$transport = match (...)` and before or after `init()`:

```php
if ($driver !== self::DRIVER_MEMORY) {
    $apiKey = (string)(($driverList[$driver]['apiKey'] ?? ''));
    if (method_exists($transport, 'setApiKey')) {
        $transport->setApiKey($apiKey);
    }
}
$transport->init();
return $transport;
```

(If `init()` already ran inside AbstractKeyed constructors, calling `setApiKey` after construction is fine — order: create → setApiKey → init if not already inited. For keyed transports constructed with `init()` in ctor, setApiKey **after** `new` and **after** any outer `init()` is still OK because encryption is per write/read.)

Add to each shared driver in `000-Queue.php`:

```php
'apiKey' => '',
```

- [ ] **Step 4: Run tests**

Run: `vendor/bin/phpunit tests/QueueFactoryTransportTest.php`

Expected: PASS

- [ ] **Step 5: Commit (only if user asked)**

```bash
git add meowbase/Queue/QueueFactory.php meowbase-data/config/Queue/000-Queue.php tests/QueueFactoryTransportTest.php
git commit -m "feat(queue): apply per-driver apiKey from Queue config"
```

---

