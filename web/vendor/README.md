# Vendored libraries

This folder holds the open-source libraries the web app uses, copied from their published npm packages and changed only as listed under Changes below. There's no build step, so they're committed as published, which for several of them means minified. Nothing here is our own code in minified form: ours are `index.js` (it re-exports the UI runtime), `manifest.json` and this file. Each library's license text, as its package publishes it, is here as `LICENSE-<library>.txt`, pinned and checked like its code.

This file is written from `manifest.json` by `node scripts/vendor.mjs --readme`; don't edit it by hand.

## Checking them

- `node scripts/vendor.mjs --check-upstream` downloads every file below from the npm CDN, checks it against the upstream fingerprint, makes the documented changes, and confirms the result is byte for byte the committed file. It needs Node 18 or later and nothing else.
- `node scripts/vendor.mjs --verify` checks the committed files against the manifest without downloading anything. Every deploy runs it and refuses to ship on a mismatch.
- To check one by hand, download the linked file and compare: `curl -sL <link> | shasum -a 256` gives the upstream fingerprint. To skip the CDN, `npm pack <package>@<version>` fetches the package from the npm registry itself; the file is at its path inside.

## Files

Fingerprints are SHA-256. "In the tree" differs from upstream only where the file was changed, as described under the table.

| File | Package | License | Upstream file | Upstream SHA-256 | In the tree |
|---|---|---|---|---|---|
| `preact.module.js` | [preact](https://www.npmjs.com/package/preact/v/11.2.0) 11.2.0 | MIT | [`dist/preact.mjs`](https://cdn.jsdelivr.net/npm/preact@11.2.0/dist/preact.mjs) | `bdcbd9abdf2c77c5c45326eab42191e949222d479d0d5f69467387a77040cb55` | `225d7a773766e6fb2cfcc45274fe41d2059f5782f3f2c4569aa5132a2d3a2902` (changed, see below) |
| `hooks.module.js` | [preact](https://www.npmjs.com/package/preact/v/11.2.0) 11.2.0 | MIT | [`hooks/dist/hooks.mjs`](https://cdn.jsdelivr.net/npm/preact@11.2.0/hooks/dist/hooks.mjs) | `e862ab2973aa6455eaa0f77c5d832d2157d6be59a17c8ba546550a575b58c6b4` | `8525ec58dbc9b1957f7ca19058a99cf261cd12f27b24c6132749e9444936166c` (changed, see below) |
| `htm.module.js` | [htm](https://www.npmjs.com/package/htm/v/3.1.1) 3.1.1 | Apache-2.0 | [`dist/htm.module.js`](https://cdn.jsdelivr.net/npm/htm@3.1.1/dist/htm.module.js) | `ab33dd3f38059b9be4d5f5350128eefb2356639c4e0bbe9d9e8b3ba75847e9e4` | same |
| `squire/squire-raw.js` | [squire-rte](https://www.npmjs.com/package/squire-rte/v/2.4.11) 2.4.11 | MIT | [`dist/squire-raw.js`](https://cdn.jsdelivr.net/npm/squire-rte@2.4.11/dist/squire-raw.js) | `68dc1a8dea1b07cdb7cbc725b53c7ff5236f255539b29bde68a304cd02a727e4` | same |
| `squire/purify.min.js` | [dompurify](https://www.npmjs.com/package/dompurify/v/3.5.0) 3.5.0 | (MPL-2.0 OR Apache-2.0) | [`dist/purify.min.js`](https://cdn.jsdelivr.net/npm/dompurify@3.5.0/dist/purify.min.js) | `f69a46022ab1f53e969c8ebbca98172c8995785a9b3be72ea4a12d25b1a1bf67` | same |
| `leaflet/leaflet.js` | [leaflet](https://www.npmjs.com/package/leaflet/v/1.9.4) 1.9.4 | BSD-2-Clause | [`dist/leaflet.js`](https://cdn.jsdelivr.net/npm/leaflet@1.9.4/dist/leaflet.js) | `db49d009c841f5ca34a888c96511ae936fd9f5533e90d8b2c4d57596f4e5641a` | same |
| `leaflet/leaflet.css` | [leaflet](https://www.npmjs.com/package/leaflet/v/1.9.4) 1.9.4 | BSD-2-Clause | [`dist/leaflet.css`](https://cdn.jsdelivr.net/npm/leaflet@1.9.4/dist/leaflet.css) | `a7837102824184820dfa198d1ebcd109ff6d0ff9a2672a074b9a1b4d147d04c6` | same |
| `leaflet/images/marker-icon.png` | [leaflet](https://www.npmjs.com/package/leaflet/v/1.9.4) 1.9.4 | BSD-2-Clause | [`dist/images/marker-icon.png`](https://cdn.jsdelivr.net/npm/leaflet@1.9.4/dist/images/marker-icon.png) | `574c3a5cca85f4114085b6841596d62f00d7c892c7b03f28cbfa301deb1dc437` | same |
| `leaflet/images/marker-icon-2x.png` | [leaflet](https://www.npmjs.com/package/leaflet/v/1.9.4) 1.9.4 | BSD-2-Clause | [`dist/images/marker-icon-2x.png`](https://cdn.jsdelivr.net/npm/leaflet@1.9.4/dist/images/marker-icon-2x.png) | `00179c4c1ee830d3a108412ae0d294f55776cfeb085c60129a39aa6fc4ae2528` | same |
| `leaflet/images/marker-shadow.png` | [leaflet](https://www.npmjs.com/package/leaflet/v/1.9.4) 1.9.4 | BSD-2-Clause | [`dist/images/marker-shadow.png`](https://cdn.jsdelivr.net/npm/leaflet@1.9.4/dist/images/marker-shadow.png) | `264f5c640339f042dd729062cfc04c17f8ea0f29882b538e3848ed8f10edb4da` | same |
| `LICENSE-preact.txt` | [preact](https://www.npmjs.com/package/preact/v/11.2.0) 11.2.0 | MIT | [`LICENSE`](https://cdn.jsdelivr.net/npm/preact@11.2.0/LICENSE) | `1fe6958409c8c257a70c587a18b6f7f412b179b456630790d30b2ec9a8e4b7d4` | same |
| `LICENSE-htm.txt` | [htm](https://www.npmjs.com/package/htm/v/3.1.1) 3.1.1 | Apache-2.0 | [`LICENSE`](https://cdn.jsdelivr.net/npm/htm@3.1.1/LICENSE) | `740725f7252e750af735d0028cc534970772f513331e9f68150fede8fb3ce00f` | same |
| `LICENSE-squire.txt` | [squire-rte](https://www.npmjs.com/package/squire-rte/v/2.4.11) 2.4.11 | MIT | [`LICENSE`](https://cdn.jsdelivr.net/npm/squire-rte@2.4.11/LICENSE) | `dfc8ece415ad5f0d71c5d40165465854e087ac3f4e150fa25bd169b4b48cad69` | same |
| `LICENSE-dompurify.txt` | [dompurify](https://www.npmjs.com/package/dompurify/v/3.5.0) 3.5.0 | (MPL-2.0 OR Apache-2.0) | [`LICENSE`](https://cdn.jsdelivr.net/npm/dompurify@3.5.0/LICENSE) | `cfc7749b96f63bd31c3c42b5c471bf756814053e847c10f3eb003417bc523d30` | same |
| `LICENSE-leaflet.txt` | [leaflet](https://www.npmjs.com/package/leaflet/v/1.9.4) 1.9.4 | BSD-2-Clause | [`LICENSE`](https://cdn.jsdelivr.net/npm/leaflet@1.9.4/LICENSE) | `53e8dc25862014e4324741ca18fbe3611e11d42ef69f59f86ea8c5389647d4cb` | same |

## Changes

- `preact.module.js`: The last line, a `//# sourceMappingURL=` comment pointing at a source map we don't ship, is removed. The code is in `scripts/vendor.mjs` (`TRANSFORMS`).
- `hooks.module.js`: As above, and `from"preact"` becomes `from"./preact.module.js"`, so it imports the copy next to it (there's no import map). The code is in `scripts/vendor.mjs` (`TRANSFORMS`).

Everything else is exactly as published.

## Upgrading

Change the version in `manifest.json`, run `node scripts/vendor.mjs --fetch <file>`, review the new file and fingerprints, run the test suites, and commit both. See `docs/dependencies.md`.
