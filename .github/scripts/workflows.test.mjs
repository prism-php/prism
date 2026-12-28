import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import { test } from 'node:test';
import { URL } from 'node:url';
import { NOT_REQUIRED, REQUIRED } from './release-guard.mjs';

const folder = new URL('../workflows/', import.meta.url);
const workflows = Object.fromEntries(readdirSync(folder).map((name) => [name, readFileSync(new URL(name, folder), 'utf8')]));

/** The steps of a workflow that use an action, each as its own piece of text. */
const uses = Object.entries(workflows).flatMap(([name, text]) => text.split(/^ {6}- /m).slice(1)
  .filter((step) => /^\s*uses:/m.test(step)).map((step) => ({ name, step })));

/** The two whose releases are named without a v. */
const plain = ['shivammathur/setup-php', 'ramsey/composer-install'];

test('every action is taken by commit id, with its version beside it', () => {
  assert.equal(uses.length, Object.values(workflows).join('').match(/^[ -]*uses:/gm).length);
  for (const { name, step } of uses) {
    const [, action, version] = /uses: ([\w./-]+)@[0-9a-f]{40} # (\S+)\n/.exec(step) ?? [];
    assert.match(version ?? 'none', plain.includes(action) ? /^\d+\.\d+\.\d+$/ : /^v\d+\.\d+\.\d+$/, name);
  }
});

test('one action has one commit id everywhere', () => {
  const ids = new Map();
  for (const { step } of uses) {
    const [, action, id] = /uses: ([\w./-]+)@(\S+ # \S+)/.exec(step);
    assert.equal(ids.get(action) ?? id, id, action);
    ids.set(action, id);
  }
});

test('no checkout keeps its token', () => {
  const checkouts = uses.filter(({ step }) => step.includes('uses: actions/checkout@'));
  assert(checkouts.length > 0);
  for (const { name, step } of checkouts) assert.match(step, /^ {10}persist-credentials: false$/m, name);
});

test('another repository is taken by commit id', () => {
  const others = uses.filter((use) => /^ {10}repository:/m.test(use.step));
  assert(others.length > 0);
  for (const { name, step } of others) assert.match(/^ {10}ref: (.+)$/m.exec(step)?.[1] ?? 'none', /^[0-9a-f]{40}$/, name);
});

test('the tool that require-checker.yml fetches has a whole version', () => {
  assert.match(workflows['require-checker.yml'], /^ {10}tools: composer-require-checker:\d+\.\d+\.\d+$/m);
});

test('the guard knows every workflow, and waits only for those that run for main and for a release branch', () => {
  assert.deepEqual([...REQUIRED, ...Object.keys(NOT_REQUIRED)].sort(), Object.keys(workflows).sort());
  for (const reason of Object.values(NOT_REQUIRED)) assert(reason.length > 20);
  for (const name of REQUIRED) {
    const on = /^on:\n((?:[ #].*\n|\n)+)/m.exec(workflows[name])[1];
    const push = /^ {2}push:\n((?: {4}.*\n)+)/m.exec(on)[1];
    assert.match(push, /^ {4}branches:(?: \[main, "\*\.x"\]\n|\n {6}- main\n {6}- "\*\.x"\n)$/, name);
  }
});

test('publish.yml asks every question before it creates the release', () => {
  const text = workflows['publish.yml'];
  const at = (piece) => { const index = text.indexOf(piece); assert(index >= 0, piece); assert.equal(text.indexOf(piece, index + 1), -1, piece); return index; };
  const order = ['release-guard.mjs commit\n', 'release-guard.mjs runs\n', 'release-guard.mjs tag "', 'sh tools/check-release-notes.sh "', '\n  release:\n    name: Create the GitHub release\n    needs: guard\n', 'release-guard.mjs confirm "', 'gh release view ', 'gh release create ', '\n  distribution:\n'].map(at);
  assert.deepEqual(order, [...order].sort((a, b) => a - b));
  assert.doesNotMatch(text, /continue-on-error/);
});
