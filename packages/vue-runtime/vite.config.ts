import { readFileSync } from 'node:fs'
import { createHash } from 'node:crypto'
import { resolve } from 'node:path'
import { defineConfig } from 'vite'
import type { Plugin } from 'vite'
import vue from '@vitejs/plugin-vue'
import tailwindcss from '@tailwindcss/vite'

const devProxyTarget = process.env.DECKCORE_DEV_PROXY_TARGET || process.env.FLOWDESK_DEV_PROXY_TARGET || 'http://127.0.0.1:8100'
const buildOutDir = process.env.DECKCORE_OUT_DIR || process.env.FLOWDESK_OUT_DIR || 'dist-runtime'

function pad(value: number, length = 2) {
  return String(value).padStart(length, '0')
}

function buildVersionManifest(date: Date) {
  return {
    version: [
      pad(date.getUTCFullYear(), 4),
      pad(date.getUTCMonth() + 1),
      pad(date.getUTCDate()),
      pad(date.getUTCHours()),
      pad(date.getUTCMinutes()),
      pad(date.getUTCSeconds()),
      pad(date.getUTCMilliseconds(), 3)
    ].join(''),
    builtAt: date.toISOString()
  }
}

function buildDate() {
  const configured = process.env.FLOWDESK_BUILD_DATE
  if (!configured) {
    return new Date()
  }
  const date = new Date(configured)
  if (Number.isNaN(date.getTime())) {
    throw new Error('FLOWDESK_BUILD_DATE must be an ISO-8601 date')
  }
  return date
}

function flowDeskBuildVersionPlugin(): Plugin {
  let manifest = buildVersionManifest(buildDate())

  return {
    name: 'flowdesk-build-version',
    apply: 'build',
    buildStart() {
      manifest = buildVersionManifest(buildDate())
    },
    generateBundle() {
      this.emitFile({
        type: 'asset',
        fileName: 'version.json',
        source: JSON.stringify(manifest, null, 2) + '\n'
      })
    }
  }
}

function flowDeskVendorAssetsPlugin(): Plugin {
  const assets = {
    'vendor/echarts.min.js': resolve(__dirname, 'node_modules/echarts/dist/echarts.min.js'),
    'vendor/xlsx.min.js': resolve(__dirname, 'node_modules/xlsx-js-style/dist/xlsx.min.js')
  }

  return {
    name: 'flowdesk-vendor-assets',
    apply: 'build',
    generateBundle() {
      Object.entries(assets).forEach(([fileName, sourceFile]) => {
        this.emitFile({
          type: 'asset',
          fileName,
          source: readFileSync(sourceFile)
        })
      })
    }
  }
}

/** Declare the stylesheet encoding even when the static server omits its charset. */
function flowDeskCssCharsetPlugin(): Plugin {
  return {
    name: 'flowdesk-css-charset',
    enforce: 'post',
    apply: 'build',
    generateBundle(_options, bundle) {
      const css = bundle['flowdesk.css']
      if (css && css.type === 'asset') {
        const source = typeof css.source === 'string' ? css.source : Buffer.from(css.source).toString('utf8')
        if (!source.startsWith('@charset "UTF-8";')) {
          css.source = '@charset "UTF-8";\n' + source
        }
      }
    }
  }
}

function flowDeskAssetManifestPlugin(): Plugin {
  const entry = 'flowdesk.umd.js'
  const moduleEntry = 'flowdesk.es.js'
  const styles = ['flowdesk.css']
  const vendors = [
    'vendor/echarts.min.js',
    'vendor/xlsx.min.js'
  ]
  const collectedBundle: Record<string, any> = {}

  return {
    name: 'flowdesk-asset-manifest',
    enforce: 'post',
    apply: 'build',
    generateBundle(options, bundle) {
      Object.assign(collectedBundle, bundle)
      if (options.format && options.format !== 'umd') {
        return
      }
      const descriptor = (file: string) => {
        const output = collectedBundle[file]
        if (!output) {
          throw new Error(`FlowDesk asset manifest is missing build output: ${file}`)
        }
        const source = output.type === 'chunk' ? output.code : output.source
        const bytes = typeof source === 'string' ? Buffer.from(source) : Buffer.from(source)
        return {
          file,
          size: bytes.byteLength,
          sha256: createHash('sha256').update(bytes).digest('hex')
        }
      }
      const initialChunkFiles: string[] = []
      const visited = new Set<string>()
      const collectStaticImports = (file: string) => {
        if (visited.has(file)) {
          return
        }
        visited.add(file)
        const output = collectedBundle[file]
        if (!output || output.type !== 'chunk') {
          return
        }
        ;(output.imports || []).forEach((importedFile: string) => {
          if (importedFile.startsWith('chunks/') && !initialChunkFiles.includes(importedFile)) {
            initialChunkFiles.push(importedFile)
          }
          collectStaticImports(importedFile)
        })
      }
      collectStaticImports(moduleEntry)
      this.emitFile({
        type: 'asset',
        fileName: 'assets-manifest.json',
        source: JSON.stringify({
          contractVersion: 1,
          schemaVersion: 'flowdesk.page.v1',
          entry: descriptor(entry),
          moduleEntry: descriptor(moduleEntry),
          initialChunks: initialChunkFiles.map(descriptor),
          standaloneChunks: Object.values(collectedBundle)
            .filter((output) => output.type === 'chunk'
              && typeof output.facadeModuleId === 'string'
              && output.facadeModuleId.endsWith('/standalone/StandaloneRuntimeHost.ts'))
            .map((output) => descriptor(output.fileName)),
          chunks: Object.values(collectedBundle)
            .filter((output) => output.type === 'chunk' && output.fileName.startsWith('chunks/'))
            .map((output) => descriptor(output.fileName)),
          styles: styles.map(descriptor),
          vendors: vendors.map(descriptor),
          pages: Object.values(collectedBundle)
            .filter((output) => output.type === 'chunk'
              && typeof output.facadeModuleId === 'string'
              && output.facadeModuleId.endsWith('/demo/CustomInsightPage.vue'))
            .map((output) => ({
              key: 'demo.custom-insight',
              ...descriptor(output.fileName)
            }))
        }, null, 2) + '\n'
      })
    }
  }
}

export default defineConfig({
  plugins: [vue(), tailwindcss(), flowDeskBuildVersionPlugin(), flowDeskVendorAssetsPlugin(), flowDeskCssCharsetPlugin(), flowDeskAssetManifestPlugin()],
  define: {
    'process.env.NODE_ENV': JSON.stringify('production'),
    'process.env': '{}'
  },
  server: {
    proxy: {
      '/api/deckcore': {
        target: devProxyTarget,
        changeOrigin: true
      },
      '/deckcore': {
        target: devProxyTarget,
        changeOrigin: true
      },
      '/api/flowdesk': {
        target: devProxyTarget,
        changeOrigin: true
      },
      '/flowdesk': {
        target: devProxyTarget,
        changeOrigin: true
      },
      '/static': {
        target: devProxyTarget,
        changeOrigin: true
      }
    }
  },
  test: {
    environment: 'jsdom',
    restoreMocks: true,
    clearMocks: true,
    // 页面级测试会并发导入大量组件，收敛并发并放宽钩子/用例超时。
    maxWorkers: 4,
    hookTimeout: 30_000,
    testTimeout: 15_000
  },
  build: {
    outDir: buildOutDir,
    emptyOutDir: true,
    lib: {
      entry: resolve(__dirname, 'src/main.ts'),
      name: 'FlowDesk',
      formats: ['es', 'umd'],
      fileName: (format) => format === 'es' ? 'flowdesk.es.js' : 'flowdesk.umd.js',
      cssFileName: 'flowdesk'
    },
    rollupOptions: {
      output: {
        chunkFileNames: (chunkInfo) => chunkInfo.facadeModuleId?.endsWith('/demo/CustomInsightPage.vue')
          ? 'pages/[name]-[hash].js'
          : 'chunks/[name]-[hash].js'
      }
    }
  }
})
