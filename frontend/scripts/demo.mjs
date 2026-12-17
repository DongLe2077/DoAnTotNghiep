import {spawn} from 'node:child_process'
import {createServer} from 'file:///D:/KLTN-redesign/frontend/node_modules/vite/dist/node/index.js'
import vue from 'file:///D:/KLTN-redesign/frontend/node_modules/@vitejs/plugin-vue/dist/index.mjs'
import {randomBytes} from 'node:crypto'
import {mkdirSync,existsSync} from 'node:fs'
import {resolve} from 'node:path'
import {fileURLToPath} from 'node:url'

const base=resolve('D:/KLTN/.cache/local-presentation-20261213')
const backend=fileURLToPath(new URL('../../backend',import.meta.url))
const frontend=fileURLToPath(new URL('..',import.meta.url))
const storage=resolve(base,'storage')
const database=resolve(base,'rentbase.sqlite')
if(!existsSync(database)||!existsSync(resolve(storage,'app')))throw new Error('Thiếu bộ dữ liệu kế hoạch local. Hãy nạp bộ demo trước khi khởi động.')
const port=5174
const apiPort=18001
for(const item of ['logs','uploads','framework/cache/data','framework/sessions','framework/views','app/private','app/public']) {
  mkdirSync(resolve(storage,item),{recursive:true})
}
const env={...process.env,
 APP_ENV:'local', APP_KEY:'base64:'+randomBytes(32).toString('base64'),
 DB_CONNECTION:'sqlite',DB_DATABASE:database,DB_URL:'',DB_FOREIGN_KEYS:'true',
 PROPERTY_TENANCY_ENABLED:'true',PAYOS_ENABLED:'false',PAYOS_CLIENT_ID:'',PAYOS_API_KEY:'',PAYOS_CHECKSUM_KEY:'',
 LARAVEL_STORAGE_PATH:storage, SESSION_DRIVER:'file',SESSION_COOKIE:'rentbase_local_presentation',
 SESSION_DOMAIN:'null',SESSION_SECURE_COOKIE:'false', CACHE_STORE:'file',LOG_CHANNEL:'single',MAIL_MAILER:'array',
 BROADCAST_CONNECTION:'null',PUSHER_APP_ID:'',PUSHER_APP_KEY:'',PUSHER_APP_SECRET:'',
 CORS_ALLOWED_ORIGINS:'http://127.0.0.1:'+port,
}
const child=spawn('php',['-d','display_errors=0','-d','upload_tmp_dir='+resolve(storage,'uploads'),'-S','127.0.0.1:'+apiPort,
 '-t',resolve(backend,'public'),resolve(frontend,'scripts/demo-router.php')],{cwd:backend,env,windowsHide:true,stdio:'inherit'})
child.on('exit',code=>{if(code)process.exit(code)})
const server=await createServer({ configFile:false,root:frontend,plugins:[vue()],
 resolve:{alias:{'@':resolve(frontend,'src')}},cacheDir:resolve(base,'vite-cache'),
 server:{host:'127.0.0.1',port,strictPort:true,watch:{ignored:['**/vendor/**','**/node_modules/**']},
  fs:{deny:['.env','.env.*','**/*.sqlite','**/storage/**','**/*.php','**/*.pem','**/.git/**']},
  proxy:{'/api':{target:'http://127.0.0.1:'+apiPort,changeOrigin:true}}}})
try{await server.listen();server.printUrls();process.stdout.write('Bộ demo kế hoạch: admin, user, ducanh / 12345678. SQLite: '+database+'\n')}catch(e){child.kill();throw e}
async function stop(){child.kill();await server.close();process.exit()}
process.once('SIGINT',stop)
process.once('SIGTERM',stop)
