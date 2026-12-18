'use strict';

/*
 * Renders previews as the editor runtime shows them, for the PHP tests that compare the editor with the page
 * (tests/Unit/Editor/EditorParityTest.php). Reads a JSON list of {html, blockProps} on stdin, writes the list of mounted
 * trees (see harness.js) on stdout.
 */

const { load } = require('./harness.js');

let input = '';

process.stdin.setEncoding('utf8');
process.stdin.on('data', (chunk) => {
    input += chunk;
});
process.stdin.on('end', () => {
    const runtime = load();
    const cases = JSON.parse(input);

    process.stdout.write(JSON.stringify(cases.map((item) => runtime.render(item.html, item.blockProps || undefined))));
});
