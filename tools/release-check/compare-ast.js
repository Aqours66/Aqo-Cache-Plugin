// Fails when a minified file is not the same program as its source (compares syntax trees, not just "does it parse").
const fs = require('fs');
const acorn = require('acorn');

const parse = (code) => {
	const opts = { ecmaVersion: 'latest', allowHashBang: true };
	try {
		return acorn.parse(code, { ...opts, sourceType: 'script' });
	} catch (e) {
		return acorn.parse(code, { ...opts, sourceType: 'module' });
	}
};
const shape = (tree) => JSON.stringify(tree, function (key, value) {
	if (key === 'start' || key === 'end' || (key === 'raw' && this.type === 'Literal')) return undefined;
	return typeof value === 'bigint' ? value.toString() : value;
});

const pairs = JSON.parse(fs.readFileSync(process.argv[2] + '/pairs.json'));
let bad = 0, compared = 0;
for (const [src, min] of pairs) {
	let before;
	try {
		before = shape(parse(fs.readFileSync(src, 'utf8').replace(/^\uFEFF/, '')));
	} catch (e) {
		console.log(`skipped (source does not parse): ${src}`);
		continue;
	}
	compared++;
	try {
		if (shape(parse(fs.readFileSync(min, 'utf8'))) !== before) {
			bad++;
			console.log(`CHANGED: ${src}`);
		}
	} catch (e) {
		bad++;
		console.log(`BROKEN: ${src}: ${e.message}`);
	}
}
console.log(`${compared} compared, ${bad} bad`);
process.exit(bad || !compared ? 1 : 0);
