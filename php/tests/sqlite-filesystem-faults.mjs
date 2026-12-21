import assert from "node:assert/strict";
import {execFileSync} from "node:child_process";
import {mkdtempSync,rmSync,chmodSync,openSync,closeSync,writeSync,fsyncSync,unlinkSync,statfsSync,statSync,realpathSync,readdirSync} from "node:fs";
import {tmpdir} from "node:os";
import {join,dirname} from "node:path";
import {fileURLToPath} from "node:url";
import {DatabaseSync} from "node:sqlite";
const worker=fileURLToPath(new URL("./sqlite-filesystem-worker.php",import.meta.url));
const mode=process.argv[2];
assert.ok(["permission","full"].includes(mode));
assert.notEqual(process.getuid(),0,"Must run as unprivileged user");
let dir;
if(mode==="full"){
  assert.equal(process.env.GITHUB_ACTIONS,"true");
  assert.equal(process.env.IDEMPOTENCYKIT_ISOLATED_FULL,"1");
  const mount=realpathSync(process.argv[3]);
  assert.match(mount,/^\/tmp\/idk-full\.[A-Za-z0-9]+\/mount$/);
  const fs=statfsSync(mount);
  assert.equal(fs.type,0xef53);
  assert.ok(fs.blocks*fs.bsize<=40*1024*1024);
  assert.notEqual(statSync(mount).dev,statSync(dirname(mount)).dev);
  dir=mkdtempSync(join(mount,"php-"));
}else dir=mkdtempSync(join(tmpdir(),"idk-php-permission-"));
const file=join(dir,"orders.db");
function invoke(mode,key=""){
  const output=execFileSync("php",[worker,mode,file,key],{encoding:"utf8",timeout:15000});
  return output ? JSON.parse(output):null;
}
function count(){
  const db=new DatabaseSync(file,{readOnly:true});
  try{
    const orders=db.prepare("SELECT COUNT(*) n FROM orders").get().n;
    const total=db.prepare("SELECT COUNT(*) n FROM idempotencykit_records").get().n;
    const completed=db.prepare("SELECT COUNT(*) n FROM idempotencykit_records WHERE state='completed'").get().n;
    assert.equal(total,completed);return [orders,total];
  }finally{db.close();}
}
function drain(path,blockSize,limit){
  let fd,written=0;
  try{
    fd=openSync(path,"wx");
    const block=Buffer.alloc(blockSize,0x5a);
    while(written<limit){
      const n=writeSync(fd,block);assert.ok(n>0);written+=n;fsyncSync(fd);
    }
    assert.fail("Fixture never reached ENOSPC");
  }catch(e){if(e.code!=="ENOSPC")throw e;return written;}
  finally{if(fd!==undefined)closeSync(fd);}
}
function unavailable(result){assert.equal(result.status,"unavailable",JSON.stringify(result));}
try{
  invoke("init");
  const old=invoke("execute","old");assert.equal(old.status,"executed");assert.deepEqual(count(),[1,1]);
  const filler=join(dir,"fill"),probe=join(dir,"probe");
  const files=readdirSync(dir).map(n=>join(dir,n));
  try{
    if(mode==="permission"){
      for(const p of files)chmodSync(p,0o400);
      chmodSync(dir,0o500);
      assert.throws(()=>openSync(file,"r+"),{code:"EACCES"});
      assert.throws(()=>openSync(probe,"wx"),{code:"EACCES"});
    }else{
      const written=drain(filler,65536,40*1024*1024);
      const more=drain(probe,statfsSync(dir).bsize,40*1024*1024-written);
      console.log("Actual ext4 ENOSPC: allocated "+(written+more)+" bytes");
    }
    const fresh=invoke("execute","new");unavailable(fresh);
    const replay=invoke("execute","old");
    if(replay.status==="replayed")assert.deepEqual(replay,{...old,status:"replayed",calls:0});
    else {unavailable(replay);assert.equal(replay.calls,0);}
  }finally{
    if(mode==="permission"){chmodSync(dir,0o700);for(const p of files)chmodSync(p,0o600);}
    else for(const p of [filler,probe]){try{unlinkSync(p);}catch(e){if(e.code!=="ENOENT")throw e;}}
  }
  assert.deepEqual(count(),[1,1],"No partial durable write");
  assert.deepEqual(invoke("execute","old"),{...old,status:"replayed",calls:0});
  const recovered=invoke("execute","new");assert.equal(recovered.status,"executed");assert.equal(recovered.calls,1);
  assert.deepEqual(invoke("execute","new"),{...recovered,status:"replayed",calls:0});
  assert.deepEqual(count(),[2,2]);
  console.log("PASS real "+mode+" failure, no partial commit, exact replay and recovery");
}finally{rmSync(dir,{recursive:true,force:true});}
