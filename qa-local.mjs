// Run from the repository root: node qa-local.mjs
// No live DB, no live integrations, no customer-data screenshots.
import { spawnSync } from 'node:child_process';
import { readdirSync, existsSync, writeFileSync } from 'node:fs';
import { resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';
import { randomBytes } from 'node:crypto';

const root=dirname(fileURLToPath(import.meta.url));
const backend=resolve(root,'backend'), mini=resolve(root,'mini-app');
const env={...process.env,APP_ENV:'testing',APP_DEBUG:'false',APP_KEY:'base64:'+randomBytes(32).toString('base64'),
  APP_CONFIG_CACHE:resolve(backend,'bootstrap/cache/qa-local-nonexistent-'+randomBytes(8).toString('hex')+'.php'),
  QA_LOCAL_AUTOMATION:'1',DB_CONNECTION:'sqlite',DB_DATABASE:':memory:',DB_URL:'',CACHE_STORE:'array',SESSION_DRIVER:'array',QUEUE_CONNECTION:'sync',MAIL_MAILER:'array',
  DISCOURSE_INTERNAL_URL:'',DISCOURSE_EXTERNAL_URL:'https://forum.example.test',FORUM_BASE_URL:'https://forum.example.test',GLPI_BASE_URL:'https://glpi.example.test',AUTHENTIK_BASE_URL:'https://auth.example.test'};
// Tests explicitly configure fake credentials/URLs where required. Never inherit
// integration secrets from a shell; an empty process variable also masks dotenv.
for(const key of ['GLPI_APP_TOKEN','GLPI_USER_TOKEN','GLPI_OAUTH_CLIENT_ID','GLPI_OAUTH_CLIENT_SECRET','GLPI_OAUTH_USERNAME','GLPI_OAUTH_PASSWORD','DISCOURSE_CONNECT_SECRET','DISCOURSE_INTERACTIONS_API_KEY','DISCOURSE_PROVISION_API_KEY','DISCOURSE_RESIDENT_API_KEY','DISCOURSE_MINIAPP_REVIEW_API_KEY','DISCOURSE_ZALO_CLIENT_SECRET','AUTHENTIK_OAUTH_CLIENT_SECRET','AUTHENTIK_OAUTH_PRIVATE_KEY','AUTHENTIK_PROVISION_TOKEN','ZALO_APP_SECRET','ZALO_MINIAPP_APP_SECRET','ZALO_MINIAPP_WEBHOOK_KEY','R2_ACCESS_KEY_ID','R2_SECRET_ACCESS_KEY','BACKEND_ADMIN_PASSWORD','DB_PASSWORD'])env[key]='';

function suite(id,command,args,cwd){
  const start=Date.now();
  const result=spawnSync(command,args,{cwd,env,encoding:'utf8',timeout:180000,maxBuffer:8*1024*1024,windowsHide:true});
  const output=(result.stdout??'')+'\n'+(result.stderr??'');
  // Keep only summary counts, never raw exception output or credentials in report.
  const php=output.match(/OK \((\d+) tests?, (\d+) assertions?\)/), node=output.match(/(?:^|\n)[#ℹ]\s*pass\s+(\d+)/), nodeFail=output.match(/(?:^|\n)[#ℹ]\s*fail\s+(\d+)/), phpFail=output.match(/Tests:\s*(\d+),\s*Assertions:\s*(\d+)(?:,\s*(?:Errors|Failures):\s*(\d+))?/);
  const stats=php?{tests:Number(php[1]),assertions:Number(php[2]),failed:0}:node&&nodeFail?{tests:Number(node[1])+Number(nodeFail[1]),assertions:0,failed:Number(nodeFail[1])}:phpFail?{tests:Number(phpFail[1]),assertions:Number(phpFail[2]),failed:Number(phpFail[3]??0)}:{tests:0,assertions:0,failed:0};
  const status=result.error?'blocked':result.status===0&&stats.tests>0?'pass':'fail';
  console.log(`${id}: ${status} (${stats.tests} tests, ${stats.assertions} assertions)`);
  if(status==='fail')for(const match of output.matchAll(/^\d+\) (Tests\\[A-Za-z0-9_\\]+::[A-Za-z0-9_]+)[\r\n]/gm))console.log('  Failed: '+match[1]);
  return {id,status,...stats,duration_ms:Math.min(300000,Date.now()-start)};
}

const checks=[];
const vendor=resolve(backend,'vendor/bin/phpunit');
if(existsSync(vendor))checks.push(suite('backend-regression','php',['-d','extension=pdo_sqlite','-d','extension=sqlite3',vendor,'--filter','QaCenterTest|MiniCrmUiTest|HelpdeskTest|GlpiHighLevelTest|GlpiSlotsTest|MiniCrmTest|AdminTicketTrashTest'],backend));
else checks.push({id:'backend-regression',status:'blocked',tests:0,assertions:0,failed:0,duration_ms:0});
const tests=readdirSync(resolve(mini,'tests')).filter(f=>f.endsWith('.test.mjs')).map(f=>resolve(mini,'tests',f));
checks.push(suite('miniapp-regression',process.execPath,['--test',...tests],mini));
const build=spawnSync('git',['rev-parse','--short','HEAD'],{cwd:root,encoding:'utf8',windowsHide:true}).stdout?.trim()||'local';
const dirty=Boolean(spawnSync('git',['diff','--quiet','HEAD'],{cwd:root,windowsHide:true}).status);
const report={format:'qa-local-v1',build:build+(dirty?' (working tree)':''),checks};
const file=resolve(root,'qa-local-report.json');
writeFileSync(file,JSON.stringify(report,null,2)+'\n');
console.log('Report: '+file+' (import vào QA Center; không phải kết quả Zalo thật).');
process.exitCode=checks.some(c=>c.status!=='pass')?1:0;
