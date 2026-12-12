import assert from 'node:assert/strict'
import { existsSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs'
import http from 'node:http'
import { tmpdir } from 'node:os'
import path from 'node:path'
import { after, test } from 'node:test'
import { fileURLToPath } from 'node:url'
import { createServer } from 'vite'

const repoRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..')
const outsideDir = mkdtempSync(path.join(tmpdir(), 'coolify-vite-outside-'))
const secretPath = path.join(outsideDir, 'secret')
const secret = 'outside-file-marker'
const codeMarker = path.join(outsideDir, 'code-ran')

writeFileSync(secretPath, secret)

function request(port, requestPath) {
  return new Promise((resolve, reject) => {
    const req = http.get(
      {
        hostname: '127.0.0.1',
        port,
        path: requestPath,
        headers: {
          host: `127.0.0.1:${port}`,
          'sec-fetch-dest': 'script',
        },
      },
      (res) => {
        const chunks = []
        res.on('data', (chunk) => chunks.push(chunk))
        res.on('end', () => {
          resolve({
            status: res.statusCode,
            body: Buffer.concat(chunks).toString('utf8'),
          })
        })
      },
    )
    req.on('error', reject)
  })
}

function virtualModuleUrl(moduleId) {
  return `/@id/${encodeURI(moduleId)}`
}

function fileReadSuffix(filePath) {
  return `\${import('${filePath}')}`
}

function codeExecutionSuffix(markerPath) {
  return (
    "${import.meta.glob('/tmp/nope',{eager:globalThis.constructor.constructor`return globalThis.process.getBuiltinModule\\u0028'child_process'\\u0029.execSync\\u0028'touch " +
    markerPath +
    "'\\u0029,false`\``})}"
  )
}

let server

test('vite dev server virtual module ids cannot read outside files or run code', async () => {
  server = await createServer({
    configFile: path.join(repoRoot, 'vite.config.js'),
    root: repoRoot,
    server: { strictPort: false, port: 0 },
    optimizeDeps: { noDiscovery: true, include: [] },
    logLevel: 'silent',
  })
  await server.listen()
  const address = server.httpServer.address()
  assert.equal(address.address, '0.0.0.0')
  const port = address.port
  const rawUrl = `/@fs${secretPath}?raw`

  const before = await request(port, rawUrl)
  assert.equal(before.status, 403)
  assert.equal(before.body.includes(secret), false)

  await request(
    port,
    virtualModuleUrl(`__vite-browser-external:${fileReadSuffix(secretPath)}`),
  )
  const afterBrowserExternal = await request(port, rawUrl)
  assert.equal(afterBrowserExternal.status, 403)
  assert.equal(afterBrowserExternal.body.includes(secret), false)

  await request(
    port,
    virtualModuleUrl(`__vite-optional-peer-dep:${fileReadSuffix(secretPath)}:parent`),
  )
  const afterPeerDep = await request(port, rawUrl)
  assert.equal(afterPeerDep.status, 403)
  assert.equal(afterPeerDep.body.includes(secret), false)

  rmSync(codeMarker, { force: true })
  await request(
    port,
    virtualModuleUrl(`__vite-browser-external:${codeExecutionSuffix(codeMarker)}`),
  )
  assert.equal(existsSync(codeMarker), false)
})

after(async () => {
  if (server) {
    await server.close()
  }
  rmSync(outsideDir, { recursive: true, force: true })
  rmSync(codeMarker, { force: true })
})
