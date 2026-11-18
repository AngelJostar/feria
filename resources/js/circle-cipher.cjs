const {publicEncrypt,createPublicKey,constants}=require('node:crypto');
let input='';
process.stdin.setEncoding('utf8');
process.stdin.on('data',chunk=>{input+=chunk;if(input.length>16000){process.stderr.write('Invalid encryption input');process.exit(1);}});
process.stdin.on('end',()=>{
 try{
  const {secret,publicKey}=JSON.parse(input);
  if(typeof secret!=='string'||!/^[a-fA-F0-9]{64}$/.test(secret)||typeof publicKey!=='string')throw Error();
  const key=createPublicKey(publicKey);
  if(key.asymmetricKeyType!=='rsa'||key.asymmetricKeyDetails.modulusLength<2048)throw Error();
  const bytes=Buffer.from(secret,'hex');
  const encrypted=publicEncrypt({key,padding:constants.RSA_PKCS1_OAEP_PADDING,oaepHash:'sha256'},bytes);
  bytes.fill(0);input='';
  process.stdout.write(encrypted.toString('base64'));
 }catch{process.stderr.write('Could not encrypt Circle authorization');process.exitCode=1;}
});

