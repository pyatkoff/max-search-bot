'use strict';
// Local authority for the disposable duplex test. The grant is supplied
// independently of the request. Only the synthetic public key leaves here.
const fs = require('node:fs');
const {generateKeyPairSync, sign} = require('node:crypto');
const {wire} = require('../tools/deployment_release');
const {privateKey, publicKey} = generateKeyPairSync('ed25519');
const authority = publicKey.export({type:'spki',format:'der'}).toString('hex');
console.log(authority);
require('node:readline').createInterface({input:process.stdin}).on('line', line => {
  const query = JSON.parse(line);
  const grant = JSON.parse(fs.readFileSync('../admission'));
  const message = {query, grant};
  const signature = sign(null, Buffer.from(wire(message)), privateKey).toString('hex');
  fs.appendFileSync('../signed.jsonl', JSON.stringify({...message, signature, authority}) + '\n');
  console.log(JSON.stringify({grant, signature}));
});
