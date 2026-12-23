// Run after the workspace and the private provider have both been built.
import assert from "node:assert/strict";
import { execFileSync } from "node:child_process";
import { cp, mkdir, mkdtemp, readFile, readdir, rm, writeFile } from "node:fs/promises";
import { join, resolve } from "node:path";
import { tmpdir } from "node:os";
import { fileURLToPath } from "node:url";

const root = fileURLToPath(new URL("../", import.meta.url));
const src = join(root,"providers/mysql");
const scratch = await mkdtemp(join(tmpdir(),"ik-mysql-"));
const dist = join(scratch,"stage");
const feed = resolve(process.argv[2]);
const json = async file => JSON.parse(await readFile(file,"utf8"));
const version = (await json(join(root,"packages/core/package.json"))).version;
const npm = (cwd,...args) => execFileSync("npm",args,{cwd,encoding:"utf8"});
try {
  const files = (await readdir(feed)).filter(x => x.endsWith(".tgz"));
  assert.equal(files.length,8,"Expected the verified workspace tarballs");
  const core = files.find(x => x === "idempotencykit-core-"+version+".tgz");
  assert.ok(core);
  const source = await json(join(src,"package.json"));
  assert.equal(source.version,version);
  assert.equal(source.peerDependencies["@idempotencykit/nestjs"],version);
  const {private: local, scripts, ...pkg} = source;
  assert.equal(local,true);
  const entry = base => ({types:base+".d.ts",default:base+".js"});
  Object.assign(pkg,{
    license:"MIT", description:"MySQL and MariaDB idempotency for Node and NestJS",
    repository:{type:"git",url:"git+https://github.com/Ahmad09ha/IdempotencyKit.git",directory:"typescript/providers/mysql"},
    exports:{".":entry("./dist/index"),"./nestjs":entry("./dist/nestjs/index")},
    files:["dist"],publishConfig:{access:"public",tag:"next",registry:"https://registry.npmjs.org/"}
  });
  pkg.dependencies["@idempotencykit/core"]=version;
  pkg.dependencies["@types/node"]="^24.0.0";
  assert.ok(!JSON.stringify(pkg).includes("file:"));
  await mkdir(dist);
  await cp(join(src,"dist"),join(dist,"dist"),{recursive:true});
  await mkdir(join(dist,"dist/sql"),{recursive:true});
  const sql = "001_idempotencykit_records.sql";
  await cp(join(root,"../spec/sql/mysql",sql),join(dist,"dist/sql",sql));
  for (const name of ["README.md","LICENSE"]) await cp(join(src,name),join(dist,name));
  assert.equal(await readFile(join(dist,"LICENSE"),"utf8"),await readFile(join(root,"../LICENSE"),"utf8"));
  await writeFile(join(dist,"package.json"),JSON.stringify(pkg,null,2)+"\n");
  const [pack] = JSON.parse(npm(dist,"pack","--ignore-scripts","--json","--pack-destination",scratch));
  assert.equal(pack.name,"@idempotencykit/mysql");
  const allowed = new Set(["LICENSE","README.md","package.json","dist/sql/"+sql]);
  for (const stem of ["index", "transaction-queue", "nestjs/index",
    "nestjs/mysql-transactional-http-options", "nestjs/mysql-transactional-http.module",
    "nestjs/mysql-transactional-http.service"]) {
    for (const suffix of [".js",".js.map",".d.ts"]) allowed.add("dist/"+stem+suffix);
  }
  for (const {path} of pack.files) assert.ok(allowed.has(path),"Unexpected tarball file: "+path);
  for (const full of [false,true]) {
    const cwd = join(scratch,full?"combined":"minimal");
    await mkdir(cwd);
    await writeFile(join(cwd,"package.json"),JSON.stringify({name:"consumer",private:true,type:"module"}));
    npm(cwd,"install","--ignore-scripts","--no-audit","--no-fund",join(scratch,pack.filename),
      ...(full?files:[core]).map(x=>join(feed,x)));
    const installed = join(cwd,"node_modules/@idempotencykit/mysql");
    assert.deepEqual(await json(join(installed,"package.json")),pkg);
    assert.deepEqual(await readFile(join(installed,"dist/sql",sql)),await readFile(join(root,"../spec/sql/mysql",sql)));
    const lock = await json(join(cwd,"package-lock.json"));
    for(const [path,meta] of Object.entries(lock.packages)) {
      if(path.includes("node_modules/@idempotencykit/")) assert.ok(meta.resolved.startsWith("file:"));
      if(!full) assert.ok(!path.includes("node_modules/@nestjs/"));
    }
    const test = [
      'import { MySqlIdempotencyStore, MySqlTransactionalExecutor, MySqlTransactionQueue } from "@idempotencykit/mysql";',
      'import assert from "node:assert/strict";',
      'assert.equal(typeof MySqlIdempotencyStore, "function");',
      'assert.equal(typeof MySqlTransactionalExecutor, "function");',
      'assert.equal(await new MySqlTransactionQueue(1,1,500).run(async()=>42),42);',
    ];
    if(full) test.push('import { MySqlTransactionalHttpModule, MySqlTransactionalHttpService } from "@idempotencykit/mysql/nestjs";',
      'assert.equal(typeof MySqlTransactionalHttpModule.forRoot,"function");',
      'assert.equal(typeof MySqlTransactionalHttpService,"function");');
    await writeFile(join(cwd,"smoke.ts"),test.join("\n"));
    execFileSync(process.execPath,[join(root,"node_modules/typescript/bin/tsc"),"--ignoreConfig","--strict",
      "--module","NodeNext","--target","ES2022","smoke.ts"],{cwd,stdio:"inherit"});
    execFileSync(process.execPath,["smoke.js"],{cwd,stdio:"inherit"});
    console.log("Verified MySQL consumer",full?"all nine packages":"core and mysql only");
  }
  await cp(join(scratch,pack.filename),join(feed,pack.filename));
} finally {
  await rm(scratch,{recursive:true,force:true});
}
