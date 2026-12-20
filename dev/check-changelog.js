const fs = require('fs');
const path = require('path');

/**
 * Validates that readme.txt contains a dedicated changelog entry for the specified version.
 *
 * @param {string} version Version string to check (e.g. "1.4.2")
 * @param {string} rootDir Root directory of the plugin
 */
function verifyChangelog(version, rootDir = path.resolve(__dirname, '..')) {
    const readmePath = path.join(rootDir, 'readme.txt');
    if (!fs.existsSync(readmePath)) {
        console.error('❌ Error: readme.txt not found.');
        process.exit(1);
    }

    const content = fs.readFileSync(readmePath, 'utf8');
    const escapedVersion = version.replace(/\./g, '\\.');
    const regex = new RegExp(`=\\s*${escapedVersion}\\s*=`, 'i');

    if (!regex.test(content)) {
        console.error(`\n❌ Operation halted: readme.txt does not contain a changelog entry for version ${version}!`);
        console.error(`   Please add a "= ${version} =" section with release notes under "== Changelog ==" in readme.txt before proceeding.\n`);
        process.exit(1);
    }
}

module.exports = { verifyChangelog };
