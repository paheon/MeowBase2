# Queue Transport API Key — Final Review

## Strengths
- **Spec Alignment:** The implementation strictly follows the provided design spec. Encryption is applied correctly only to the `data` array using AES-256-GCM.
- **Backward Compatibility:** `apiKey` defaults to empty, ensuring existing deployments remain unaffected. `MemoryQueueTransport` was properly excluded.
- **Test Coverage:** All required scenarios are covered, and the 67 tests successfully pass. The use of a trait for shared logic across multiple transports keeps the code DRY.
- **Documentation:** The user guide has been appropriately updated in both English and Traditional Chinese.

## Issues

### Minor (Should-Fix)
1. **File `receiveById` Quarantine & Double-Open:** In `FileQueueTransport::receiveById()`, the system currently opens (decrypts) every pending message while scanning. If it hits an unreadable message (e.g., wrong key), it throws and quarantines it. After renaming the matching file, it then opens the envelope a *second* time. Reading cleartext `id`/`correlationId` before decrypting, and eliminating the double-open, would improve performance and prevent unintended quarantine of non-target messages during a scan.
2. **Keyed `findPendingId` Scan Quarantine:** In `AbstractKeyedQueueTransport::findPendingId()`, calling `recordToEnvelope` attempts to decrypt every message. If one message fails to decrypt, an exception is thrown, halting the entire scan. `findPendingId` should only read the cleartext `id` and `correlationId` from the array without invoking `openEnvelopeArray`.
3. **Socket Decrypt-Fail Leak:** In `SocketQueueTransport::receive()`, if `envelopeFromResult` throws a decryption error, the exception halts the client process, but the broker has already moved the message to `processing`. The client should catch the exception, send a `fail` command to the broker, and then rethrow it to prevent the message from leaking in the broker's `processing` state.

### Minor (Optional)
4. **Factory Test Coverage:** `QueueFactoryTransportTest` only tests `QueueFactory::DRIVER_FILE` for `apiKey` application. Testing other drivers (e.g., `redis`, `socket`) would be nice but is not strictly required since the logic in `QueueFactory` applies uniformly to all non-memory drivers.
5. **Docs Demo Example:** The `Queue.md` documentation explains the `apiKey` conceptually but does not include a concrete code demo for its usage.

## Assessment
**Approved (with Should-Fix notes).**

The feature fundamentally meets the goals of the design and works as intended for isolated messages. However, before merging, the should-fix items above need to be addressed to ensure system stability during queue scanning and to prevent broker leaks on decryption failures.