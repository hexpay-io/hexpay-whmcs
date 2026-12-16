# Test fixtures

## webhooks/demo/

A real `completed` webhook sent by the Hex Pay **Demo** environment, captured on 2026-11-29 (`signAt` 2026-11-29T19:25:13.139100865Z). Used by `tests/Webhook/DemoFixtureTest.php` to prove that signature verification works on bytes signed by Hex Pay itself, not only by our own test signer.

| File | Content |
|---|---|
| `webhook_1795980313.body` | Raw POST body, byte for byte (184 bytes, sha256 `c2230dbe…255ba5`) |
| `webhook_1795980313.headers.json` | Only `Content-Type`, `X-Signature`, `X-Signature-Kid` |
| `jwks.json` | `https://api.demo.hexpay.io/v1/webhook/keys`, fetched right after the capture. Identical to the production JWKS at that time |

**Never open the `.body` file in an editor or re-save it.** Any change, even a trailing newline, breaks the signature. Copy it only with `cp` / `git mv`. `.gitattributes` marks `*.body` as binary so git does not touch line endings; the test also checks the sha256.

Format notes: `signAt` has 9 fractional digits (Go RFC3339Nano) and ends with `Z`; `X-Signature` is standard base64 with padding; JWK `x` is base64url without padding.

The payment `01a228c4-…` (orderId `fixture-1`) was created by hand for the capture and does not exist in any WHMCS, so the module answers 200 "not ours".
