# LegitX admin stylesheet source

This directory contains the editable stylesheet and the build inputs for the admin stylesheet in `assets-bundle/index.css`. It does not contain the historical demo application or execute the old plugin.

`src/index.css` is the original authored CSS. `candidates.html` is a generated inventory of the Tailwind utility classes present in the shipped stylesheet. It replaces historical template and documentation files that Tailwind originally scanned. Update the inventory when adding or removing utilities, then rebuild.

To reproduce the shipped stylesheet, use Node.js 22 and npm, from this directory:

```sh
npm ci --ignore-scripts
npm run build
sha256sum assets-bundle/index.css
```

For the original 3.6.9 bundle the expected SHA-256 is `7540ae379d5c4c27be01dcd81599edc4ea8dc801e63db6f1c1f284cb088d3635`. For 3.6.21 the candidate SHA-256 is `c1acce371c172add98c48db5b7bcc7eb8324a17c63f4846ea01cf8e1035c25f1`, generated on Windows with Node.js 24.14.1 and npm 11.11.0. The subsequent 3.6.22 and 3.6.23 stylesheet builds were verified under Node.js 22 and 24 on Windows. Future stylesheet changes will change this digest. Copy the rebuilt `assets-bundle/index.css` and accompanying font files into the plugin's `assets-bundle` after reviewing the changes.

The lockfile pins build dependencies. The build configuration does not load API keys, environment files, or private services. See `THIRD-PARTY-NOTICES.md` and the licenses in the plugin's `assets-bundle` directory for attribution.

3.6.22: the shipped CSS was mechanically renamed alongside its editable source. SHA-256: `cad3ffadb4ac9b85690bc4de9ebb3fcf6396a4b5dcaa3355e9ace9ec366ea281`. Verified on December 17, 2026, using Node.js 22.24.0 with npm 10.9.9 and Node.js 24.14.1 with npm 11.11.0. Both clean builds reproduced the shipped CSS byte-for-byte. The same stylesheet is retained in 3.6.23.
