// Uses the already locked Redocly toolchain dependencies; no new package install.
const fs=require('node:fs'),path=require('node:path'),Y=require('../../node_modules/js-yaml'),Ajv=require('../../node_modules/ajv');
const input=JSON.parse(fs.readFileSync(0,'utf8'));
if(!/^[A-Za-z][A-Za-z0-9]+$/.test(input.schema))throw Error('Invalid schema identifier');
const contract=Y.load(fs.readFileSync(path.resolve(__dirname,'../../../docs/openapi.yaml'),'utf8'));
const validator=new Ajv({allErrors:true,unknownFormats:'ignore',logger:false});validator.addSchema(contract,'atelier-api');
const check=validator.getSchema('atelier-api#/components/schemas/'+input.schema);
if(!check||!check(input.data)){process.stdout.write(JSON.stringify({valid:false,schema:input.schema,errors:(check?.errors||[]).map(e=>({keyword:e.keyword,schemaPath:e.schemaPath}))}));process.exitCode=1;}else process.stdout.write('API response matches '+input.schema);
