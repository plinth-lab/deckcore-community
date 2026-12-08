/**
 * Independent library build configuration for `@flowdesk/ui`.
 *
 * Bundles `src/ui/` primitives together with `src/theme/` design tokens into `dist-ui/`
 * without touching the main FlowDesk app bundle in `public/static/flowdesk/`.
 */
import { resolve } from 'node:path'
import { defineConfig, type Plugin } from 'vite'
import vue from '@vitejs/plugin-vue'
import tailwindcss from '@tailwindcss/vite'

/** Emit an npm-ready package manifest alongside the built `@flowdesk/ui` artifacts. */
function flowDeskUiPackageManifestPlugin(): Plugin {
  return {
    name: 'flowdesk-ui-package-manifest',
    apply: 'build',
    generateBundle() {
      const pkgManifest = {
        name: '@plinth-lab/deckcore-ui',
        version: '0.1.0',
        description: 'Plinth DeckCore Design System & Enterprise Vue 3 UI Primitives powered by Reka UI + Tailwind CSS v4 tokens',
        type: 'module',
        main: './flowdesk-ui.umd.cjs',
        module: './flowdesk-ui.es.js',
        types: './types/ui/library.d.ts',
        style: './flowdesk-ui.css',
        exports: {
          '.': {
            types: './types/ui/library.d.ts',
            import: './flowdesk-ui.es.js',
            require: './flowdesk-ui.umd.cjs'
          },
          './style.css': './flowdesk-ui.css'
        },
        sideEffects: ['./flowdesk-ui.css'],
        peerDependencies: {
          vue: '^3.5.0',
          'reka-ui': '^2.12.0',
          'lucide-vue-next': '^1.0.0',
          '@tanstack/vue-virtual': '^3.13.0',
          codemirror: '^6.0.0',
          '@codemirror/state': '^6.0.0',
          '@codemirror/view': '^6.0.0',
          '@codemirror/language': '^6.0.0',
          '@codemirror/lang-sql': '^6.0.0'
        },
        peerDependenciesMeta: {
          '@codemirror/lang-sql': {
            optional: true
          }
        }
      }
      this.emitFile({
        type: 'asset',
        fileName: 'package.json',
        source: JSON.stringify(pkgManifest, null, 2) + '\n'
      })
    }
  }
}

export default defineConfig({
  plugins: [vue(), tailwindcss(), flowDeskUiPackageManifestPlugin()],
  build: {
    outDir: resolve(__dirname, 'dist-ui'),
    emptyOutDir: true,
    lib: {
      entry: resolve(__dirname, 'src/ui/library.ts'),
      name: 'FlowDeskUI',
      formats: ['es', 'umd'],
      fileName: (format) => (format === 'es' ? 'flowdesk-ui.es.js' : 'flowdesk-ui.umd.cjs'),
      cssFileName: 'flowdesk-ui'
    },
    rollupOptions: {
      external: [
        'vue',
        'reka-ui',
        'lucide-vue-next',
        '@tanstack/vue-virtual',
        'codemirror',
        '@codemirror/state',
        '@codemirror/view',
        '@codemirror/language',
        '@codemirror/search',
        '@codemirror/lang-sql'
      ],
      output: {
        globals: {
          vue: 'Vue',
          'reka-ui': 'RekaUI',
          'lucide-vue-next': 'LucideVueNext',
          '@tanstack/vue-virtual': 'TanStackVueVirtual',
          codemirror: 'CodeMirror'
        }
      }
    }
  }
})
