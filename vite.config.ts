import react from "@vitejs/plugin-react";
import { defineConfig } from "vite";

// Builds app/islands/main.tsx into one ES module (islands.js) and one stylesheet (islands.css), with no other
// chunks: the layout links exactly these two files. scripts/js adds the fingerprint banner and moves them into
// app/templates/; `scripts/js --watch` sets ISLANDS_OUT_DIR=app/templates.
export default defineConfig({
  plugins: [react()],
  publicDir: false,
  build: {
    outDir: process.env.ISLANDS_OUT_DIR ?? ".islands-build",
    emptyOutDir: false,
    minify: true,
    cssCodeSplit: false,
    modulePreload: { polyfill: false },
    rolldownOptions: {
      input: "app/islands/main.tsx",
      output: {
        format: "es",
        entryFileNames: "islands.js",
        assetFileNames: "islands.css",
        // Rolldown's name for `inlineDynamicImports: true` (deprecated there): no code-split chunks.
        codeSplitting: false,
      },
    },
  },
});
