# Stylesheet third-party notices

The stylesheet build imports the following components. Their license notices are included in the plugin's `assets-bundle` directory. Versions below are pinned in `package-lock.json`.

- Tailwind CSS 4.2.4, Copyright Tailwind Labs, Inc. — MIT: https://github.com/tailwindlabs/tailwindcss ; `assets-bundle/LICENSE-tailwind.txt`.
- tw-animate-css 1.4.0, Copyright 2025 Wombosvideo — MIT: https://github.com/Wombosvideo/tw-animate-css ; `assets-bundle/LICENSE-tw-animate.txt`.
- shadcn 4.24.1, Copyright 2023 shadcn — MIT: https://github.com/shadcn-ui/ui ; `assets-bundle/LICENSE-shadcn.txt`.
- Geist variable font from @fontsource-variable/geist 5.2.8, Copyright 2024 The Geist Project Authors — SIL Open Font License 1.1: https://github.com/vercel/geist-font ; `assets-bundle/LICENSE-geist.txt`.

The three distributed Geist font files were verified against the locked font package. Vite 6.4.6 is a build-time tool (MIT, https://github.com/vitejs/vite). Additional dependencies in the lockfile are build-time tools; their individual license declarations are recorded in the lockfile. They are installed locally for building and are not included as executable dependencies in the plugin.

The plugin also contains inline SVG icon paths taken from Lucide. The historical source locked lucide-react 0.546.0 under ISC; portions derive from Feather under MIT. The exact historical package license, including both notices, is in `assets-bundle/LICENSE-lucide.txt`. Source: https://github.com/lucide-icons/lucide.
