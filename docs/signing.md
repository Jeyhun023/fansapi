# Updating the signing values

OnlyFans can change these values with any new build of its site. Live requests then fail with HTTP 400, the profile shows "the signing values may be outdated", and the stored data stays as it was.

A signature looks like `69351:b69b27c5...73e9:8d7:6b183a22`:

| Part | Value |
|---|---|
| `69351` | `prefix` |
| `b69b27c5...73e9` | SHA-1 of the static key, time, path and user id, joined by line breaks |
| `8d7` | Checksum, in hexadecimal: the character codes at 32 fixed positions of the SHA-1, plus a constant |
| `6b183a22` | `suffix` |

All values are in `config/onlyfans.php`. To find the current ones, open a public profile in a browser without logging in, with the developer tools open.

1. **`app_token`, `prefix`, `suffix`:** in the Network tab, open the request to `/api2/v2/users/{username}` and read its `App-Token` and `Sign` headers. Note the `Time` header too.
2. **`static_key`:** the site joins the four inputs with line breaks before it hashes them. Set a breakpoint in the small script that builds the `Sign` header and read the first input. In build 202612081710 that script was `2313.js`.
3. **`checksum_positions`:** the same script adds up 32 characters, each written as a large number modulo the length of the hash. Take every number modulo 40.
4. **`checksum_constant`:** subtract the sum of the 32 character codes from the checksum in the header. Several requests must give the same result.

Then add a captured path, time and signature to `tests/Unit/RequestSignerTest.php` and replace the old ones. If that test passes, the new values are right. Confirm it with `make fetch`.
