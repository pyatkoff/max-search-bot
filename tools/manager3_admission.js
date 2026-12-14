'use strict';

// Verify exactly one runner challenge. No key discovery or authority over SSH.
// Reuse Node's Ed25519 implementation and the publisher's canonical wire format.
const {createPublicKey, verify} = require('node:crypto');
const fs = require('node:fs');
const {wire} = require('./deployment_release');

try {
  const {authority, query, grant, signature} = JSON.parse(fs.readFileSync(0, 'utf8'));
  const der = Buffer.from(authority, 'hex');
  const key = createPublicKey({key:der, format:'der', type:'spki'});
  if (key.asymmetricKeyType !== 'ed25519' || key.export({format:'der', type:'spki'}).toString('hex') !== authority
      || !verify(null, Buffer.from(wire({query, grant})), key, Buffer.from(signature, 'hex'))) {
    process.exitCode = 1;
  }
} catch {
  process.exitCode = 1;
}
