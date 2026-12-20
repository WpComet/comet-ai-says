const { execSync } = require('child_process');
const fs = require('fs');
const path = require('path');
const os = require('os');
const { shouldInclude } = require('./sync');
const { verifyChangelog } = require('./check-changelog');

const rootDir = path.resolve(__dirname, '..');
const pkg = JSON.parse(fs.readFileSync(path.join(rootDir, 'package.json'), 'utf8'));
const version = pkg.version;
const pluginSlug = pkg.name || 'comet-ai-says';
const svnUrl = `https://plugins.svn.wordpress.org/${pluginSlug}`;

const args = process.argv.slice(2);
const isDryRun = args.includes('--dry-run');
const noTag = args.includes('--no-tag');

console.log(`\x1b[1m\x1b[36m=== WordPress.org SVN Deployment for ${pluginSlug} (v${version}) ===\x1b[0m\n`);

if (isDryRun) {
    console.log(`🔍 [DRY RUN] Simulating SVN release without committing...\n`);
}

// 0. Verify readme.txt Changelog documentation for current version
verifyChangelog(version, rootDir);

// 1. Run Pre-flight code integrity and syntax audit
console.log('🛡️  1. Running pre-flight integrity audit...');
try {
    execSync('node dev/check-integrity.js', { cwd: rootDir, stdio: 'inherit' });
} catch (err) {
    console.error('\n❌ Deployment halted: Code integrity audit failed.');
    process.exit(1);
}

// 2. Verify SVN CLI is installed
try {
    execSync('svn --version', { stdio: 'pipe' });
} catch (err) {
    console.error('❌ Error: Subversion (svn) command line client is not installed or not in PATH.');
    process.exit(1);
}

// 3. Prepare working SVN checkout
const svnDir = path.join(os.tmpdir(), `${pluginSlug}-svn-checkout`);
console.log(`\n📂 2. Setting up SVN working copy at: ${svnDir}`);

let svnRepoExists = true;

if (fs.existsSync(svnDir)) {
    try {
        console.log('   Updating existing checkout...');
        execSync(`svn update`, { cwd: svnDir, stdio: 'inherit' });
    } catch (e) {
        console.log('   Re-checking out clean copy...');
        fs.rmSync(svnDir, { recursive: true, force: true });
        try {
            execSync(`svn checkout "${svnUrl}" "${svnDir}"`, { stdio: 'inherit' });
        } catch (checkoutErr) {
            svnRepoExists = false;
        }
    }
} else {
    try {
        console.log(`   Checking out repository from ${svnUrl}...`);
        execSync(`svn checkout "${svnUrl}" "${svnDir}"`, { stdio: 'inherit' });
    } catch (checkoutErr) {
        svnRepoExists = false;
    }
}

if (!svnRepoExists) {
    if (isDryRun) {
        console.warn(`\n⚠️  Notice: Remote repository ${svnUrl} is not yet active on WordPress.org.`);
        console.warn(`   Simulating SVN staging in local temporary directory...\n`);
        fs.mkdirSync(svnDir, { recursive: true });
    } else {
        console.error(`\n❌ Error: Cannot connect to SVN repository at ${svnUrl}. Ensure the plugin is approved and SVN access is active.`);
        process.exit(1);
    }
}

const trunkDir = path.join(svnDir, 'trunk');
const assetsDir = path.join(svnDir, 'assets');
const tagsDir = path.join(svnDir, 'tags');
const tagDir = path.join(tagsDir, version);

if (!fs.existsSync(trunkDir)) fs.mkdirSync(trunkDir, { recursive: true });
if (!fs.existsSync(assetsDir)) fs.mkdirSync(assetsDir, { recursive: true });
if (!fs.existsSync(tagsDir)) fs.mkdirSync(tagsDir, { recursive: true });

// 4. Clean existing trunk files and copy fresh runtime code
console.log('\n📦 3. Synchronizing plugin runtime code to trunk/ ...');

function cleanDirPreserveSvn(targetDir) {
    if (!fs.existsSync(targetDir)) return;
    const entries = fs.readdirSync(targetDir, { withFileTypes: true });
    for (const entry of entries) {
        if (entry.name === '.svn') continue;
        const fullPath = path.join(targetDir, entry.name);
        fs.rmSync(fullPath, { recursive: true, force: true });
    }
}

cleanDirPreserveSvn(trunkDir);

// Copy runtime files to trunk using shouldInclude filter
let copiedCount = 0;
fs.cpSync(rootDir, trunkDir, {
    recursive: true,
    filter: (src) => {
        const include = shouldInclude(src);
        if (include && fs.statSync(src).isFile()) {
            copiedCount++;
        }
        return include;
    }
});
console.log(`   Copied ${copiedCount} runtime files into trunk/.`);

// 5. Synchronize .wordpress-org directory assets to assets/
console.log('\n🎨 4. Synchronizing WordPress.org assets (banners, icons, screenshots)...');
const localWpOrgAssets = path.join(rootDir, '.wordpress-org');
if (fs.existsSync(localWpOrgAssets)) {
    cleanDirPreserveSvn(assetsDir);
    const assetFiles = fs.readdirSync(localWpOrgAssets);
    for (const f of assetFiles) {
        const src = path.join(localWpOrgAssets, f);
        const dest = path.join(assetsDir, f);
        fs.copyFileSync(src, dest);
    }
    console.log(`   Synchronized ${assetFiles.length} asset files into assets/.`);
} else {
    console.warn('   ⚠️  .wordpress-org assets directory not found.');
}

// 6. Handle SVN status changes (svn add / svn delete)
console.log('\n🔍 5. Processing SVN status for additions and deletions...');

function syncSvnStatus(subDir) {
    if (!svnRepoExists) return;
    try {
        const statusOutput = execSync('svn status', { cwd: subDir, encoding: 'utf8' });
        const lines = statusOutput.split(/\r?\n/);
        for (const line of lines) {
            if (!line.trim()) continue;
            const status = line.slice(0, 1);
            const targetPath = line.slice(8).trim();
            if (!targetPath) continue;

            if (status === '?') {
                execSync(`svn add --force "${targetPath}"`, { cwd: subDir, stdio: 'inherit' });
            } else if (status === '!') {
                execSync(`svn delete --force "${targetPath}"`, { cwd: subDir, stdio: 'inherit' });
            }
        }
    } catch (e) {}
}

syncSvnStatus(trunkDir);
syncSvnStatus(assetsDir);

// 7. Create Tag
if (!noTag) {
    console.log(`\n🏷️  6. Creating SVN tag: tags/${version} ...`);
    if (fs.existsSync(tagDir)) {
        console.log(`   Tag tags/${version} already exists locally. Updating contents...`);
        cleanDirPreserveSvn(tagDir);
        fs.cpSync(trunkDir, tagDir, { recursive: true, filter: (src) => !src.includes('.svn') });
        syncSvnStatus(tagDir);
    } else {
        if (svnRepoExists) {
            console.log(`   Copying trunk to tags/${version}...`);
            execSync(`svn copy trunk "tags/${version}"`, { cwd: svnDir, stdio: 'inherit' });
        } else {
            console.log(`   Staging tags/${version} (simulated)...`);
            fs.cpSync(trunkDir, tagDir, { recursive: true });
        }
    }
}

// 8. Inspect pending SVN changes
console.log('\n📊 7. Pending SVN Status Overview:');
console.log('--------------------------------------------------');
if (svnRepoExists) {
    const totalStatus = execSync('svn status', { cwd: svnDir, encoding: 'utf8' }).trim();
    console.log(totalStatus || '(No changes detected)');
} else {
    console.log(`(Simulated staging ready: trunk/ [${copiedCount} files] and tags/${version}/ staged)`);
}
console.log('--------------------------------------------------');

if (isDryRun) {
    console.log(`\n✅ Dry run complete! No SVN commits were made.`);
    console.log(`   Working copy is staged at: ${svnDir}`);
    return;
}

// 9. Commit changes to WordPress.org SVN
const commitMsg = `Tag ${version} release`;
console.log(`\n🚀 8. Committing release to WordPress.org SVN...`);
console.log(`   Message: "${commitMsg}"`);
console.log(`   Username: wpcomet`);

try {
    execSync(`svn commit -m "${commitMsg}" --username wpcomet`, { cwd: svnDir, stdio: 'inherit' });
    console.log(`\n🎉 Successfully published ${pluginSlug} v${version} to WordPress.org!`);
    console.log(`   Public Plugin Page: https://wordpress.org/plugins/${pluginSlug}/`);
    console.log(`   (Note: It may take up to 15-30 minutes for web caches and search indexes to update)`);
} catch (commitErr) {
    console.error(`\n❌ SVN commit failed: ${commitErr.message}`);
    console.log(`\nℹ️  If authentication failed, please verify that:`);
    console.log(`   1. At least 1 hour has passed since approval email for repo activation.`);
    console.log(`   2. Your SVN password is set up at: https://profiles.wordpress.org/wpcomet/profile/edit/group/3/?screen=svn-password`);
    process.exit(1);
}
