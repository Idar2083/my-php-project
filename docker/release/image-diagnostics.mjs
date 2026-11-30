// Docker and registries can put arbitrary data in stderr. Emit only recognized
// phrases, using their canonical spelling, and never interpolate surrounding text.
const stderrPhrases = [
  'No space left on device', '401 Unauthorized', '403 Forbidden', 'unauthorized:',
  'authentication required', 'pull access denied', 'denied: access forbidden',
  'manifest unknown', 'no matching manifest', 'no such image', 'no such object',
  'Cannot connect to the Docker daemon', 'permission denied', 'dial tcp', 'no such host',
  'TLS handshake timeout', 'x509:', 'i/o timeout', 'connection refused',
  'context deadline exceeded', 'unexpected EOF', 'toomanyrequests',
]

const commands = {
  'docker-version': 'docker version',
  'php-pull': 'docker pull',
  'nginx-pull': 'docker pull',
  'php-inspect': 'docker image inspect',
  'nginx-inspect': 'docker image inspect',
  'images-ready-persist': 'state persist',
}

export function checkedImageDiagnostic(line, registry, images) {
  const match = /^Production release failed \[image-acquisition\] stage=(docker-version|images-ready-persist|(?:php|nginx)-(?:pull|inspect))(?: image=(php|nginx))? command="([^"]+)"(?: reference=([a-z0-9][a-z0-9.:/_-]+@sha256:[a-f0-9]{64}))?(?: exit_code=(0|[1-9][0-9]{0,2}))? reason=(platform|image-mismatch|invalid-response|state-write|storage-full|timeout|docker-unavailable|registry-access|network|unknown) docker_stderr="([^"]+)"$/.exec(line)
  if (!match || match[0] !== line) return undefined
  const [, stage, image, command, reference, , , stderr] = match
  const service = /^(php|nginx)-/.exec(stage)?.[1]
  if (service !== image || command !== commands[stage] || Boolean(image) !== Boolean(reference)) return undefined
  if (reference) {
    const repository = reference.split('@')[0]
    if (!registry || repository !== registry + '/' + service ||
        (images && reference !== images[service])) return undefined
  }
  if (!stderrPhrases.includes(stderr) && !['empty', 'withheld', 'not-applicable'].includes(stderr)) return undefined
  return line
}
