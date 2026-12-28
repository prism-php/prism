// Every answer of GitHub here is made up, and no case uses the network: the
// publish path itself runs on release day only.
import assert from 'node:assert/strict';
import { existsSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { spawnSync } from 'node:child_process';
import { test } from 'node:test';
import process from 'node:process';
import { Buffer } from 'node:buffer';
import { URL, fileURLToPath, pathToFileURL } from 'node:url';
import { REQUIRED } from './release-guard.mjs';

const sha = '0123456789abcdef0123456789abcdef01234567', other = 'a'.repeat(40), object = 'b'.repeat(40);

/** Runs the script. `answers` holds what GitHub says to each question; a question that is not in it gets no answer. */
function execute(t, args, answers, env = {}) {
  const root = mkdtempSync(join(tmpdir(), 'prism-release-guard-'));
  t.after(() => { assert(root.startsWith(join(tmpdir(), 'prism-release-guard-'))); rmSync(root, { recursive: true, force: true }); });
  const mock = join(root, 'mock.mjs'), output = join(root, 'output'), notes = join(root, 'notes.md'), asked = join(root, 'asked');
  writeFileSync(mock, `import cp from 'node:child_process';
import { appendFileSync } from 'node:fs';
import { syncBuiltinESMExports } from 'node:module';
const answers = ${JSON.stringify(answers)};
cp.execFileSync = (file, args) => {
  if (file !== 'gh' || args.slice(0, 5).join(' ') !== 'api --method GET -H Cache-Control: no-cache' || args.length !== 6) throw new Error('Unexpected command');
  appendFileSync(${JSON.stringify(asked)}, args[5] + ' ');
  if (!(args[5] in answers)) throw new Error('synthetic-api-secret');
  return typeof answers[args[5]] === 'string' ? answers[args[5]] : JSON.stringify(answers[args[5]]);
};
syncBuiltinESMExports();
`);
  const result = spawnSync(process.execPath, ['--import', pathToFileURL(mock).href, fileURLToPath(new URL('./release-guard.mjs', import.meta.url)), ...args.map((arg) => (arg === 'FILE' ? notes : arg))], { env: { ...process.env, NODE_OPTIONS: '', NODE_PATH: '', GITHUB_SHA: sha, GITHUB_REPOSITORY: 'owner/name', GITHUB_REF_NAME: 'v0.156.3', GITHUB_OUTPUT: output, ...env }, encoding: 'utf8', timeout: 10_000 });
  assert.doesNotMatch(result.stdout + result.stderr, /synthetic-api-secret/);

  const read = (file) => (existsSync(file) ? readFileSync(file, 'utf8') : null);
  return { ...result, output: read(output), notes: read(notes), asked: (read(asked) ?? '').split(' ').filter(Boolean) };
}
function stops(result, says) {
  assert.equal(result.status, 1, result.stdout);
  assert.match(result.stderr, /^::error::/);
  assert.match(result.stderr, says);
  assert.equal(result.output, null);
  assert.equal(result.notes, null);
}

// Where the commit is.
const compare = (branch) => `repos/owner/name/compare/${sha}...${branch}`;
const on = (status = 'ahead') => ({ status, base_commit: { sha }, merge_base_commit: { sha } });
const off = { status: 'diverged', base_commit: { sha }, merge_base_commit: { sha: other } };

for (const [name, answers, branch] of [
  ['on main', { [compare('main')]: on() }, 'main'],
  ['the tip of main', { [compare('main')]: on('identical') }, 'main'],
  ['on the release branch of its version', { [compare('main')]: off, [compare('0.156.x')]: on('identical') }, '0.156.x'],
]) {
  test('commit accepts one ' + name, (t) => {
    const result = execute(t, ['commit'], answers);
    assert.equal(result.status, 0, result.stderr);
    assert.equal(result.stdout, `${sha} is on ${branch}.\n`);
  });
}

for (const [name, more] of [['on none', {}], ['only on 0.155.x', { [compare('0.155.x')]: on() }], ['only on 0.156.x-something', { [compare('0.156.x-something')]: on() }], ['only on release/0.156.x, with a prefix', { [compare('release/0.156.x')]: on() }], ['only on v0.156.x, with a wrong prefix', { [compare('v0.156.x')]: on() }], ['only on another branch', { [compare('work')]: on() }]]) {
  test('commit refuses one ' + name, (t) => {
    const result = execute(t, ['commit'], { [compare('main')]: off, [compare('0.156.x')]: off, ...more });
    stops(result, /neither on main nor on 0\.156\.x/);
    assert.deepEqual(result.asked, [compare('main'), compare('0.156.x')]);
  });
}

for (const [name, answers] of Object.entries({
  'no answer to either question': {},
  'no answer about main': { [compare('0.156.x')]: on() },
  'no answer about the release branch': { [compare('main')]: off },
})) {
  test('commit refuses ' + name, (t) => stops(execute(t, ['commit'], answers), /GitHub gave no answer/));
}

for (const [name, answer] of Object.entries({
  'an answer that is no JSON': '<html>', 'an empty answer': {}, 'an unknown status': { ...on(), status: 'unknown' },
  'an answer about another commit': { ...on(), base_commit: { sha: other } }, 'an answer without a common commit': { status: 'ahead', base_commit: { sha } },
})) {
  test('commit refuses ' + name, (t) => stops(execute(t, ['commit'], { [compare('main')]: answer, [compare('0.156.x')]: answer }), /GitHub gave no/));
}

test('commit refuses a branch that is ahead by its word and not by its common commit', (t) => {
  const answer = { ...on(), merge_base_commit: { sha: other } };
  stops(execute(t, ['commit'], { [compare('main')]: answer, [compare('0.156.x')]: answer }), /neither on/);
});

for (const tag of ['v1', 'v0.7', 'v0.7.x', 'v0.7.2.1', 'v00.7.2', 'vnext', '0.7.2', 'v0.7.2 0.6.x', 'v0.7.2/../main', '']) {
  test(`commit refuses the odd tag "${tag}" and asks nothing`, (t) => {
    const result = execute(t, ['commit'], { [compare('main')]: on() }, { GITHUB_REF_NAME: tag });
    stops(result, /no version tag|GITHUB_REF_NAME is missing/);
    assert.deepEqual(result.asked, []);
  });
}

test('commit makes the branch from each part of the version', (t) => {
  const result = execute(t, ['commit'], { [compare('main')]: off, [compare('1.20.x')]: on() }, { GITHUB_REF_NAME: 'v1.20.3' });
  assert.equal(result.status, 0, result.stderr);
});

// Which workflows are green.
const question = (workflow) => `repos/owner/name/actions/workflows/${workflow}/runs?head_sha=${sha}&per_page=100`;
const run = (workflow, more = {}) => ({ head_sha: sha, path: `.github/workflows/${workflow}`, run_number: 7, event: 'push', status: 'completed', conclusion: 'success', ...more });
const list = (...runs) => ({ total_count: runs.length, workflow_runs: runs });
const green = () => Object.fromEntries(REQUIRED.map((workflow) => [question(workflow), list(run(workflow))]));

test('runs accepts when every required workflow is green, and asks for each', (t) => {
  const result = execute(t, ['runs'], green());
  assert.equal(result.status, 0, result.stderr);
  assert.deepEqual(result.asked, REQUIRED.map(question));
});

for (const workflow of REQUIRED) {
  for (const [name, answer, says] of [
    ['is red', list(run(workflow, { conclusion: 'failure' })), /ended with failure/],
    ['was cancelled', list(run(workflow, { conclusion: 'cancelled' })), /ended with cancelled/],
    ['is missing', list(), /has not run for a push/],
    ['is still running', list(run(workflow, { status: 'in_progress', conclusion: null })), /has not finished/],
    ['ran for another commit', list(run(workflow, { head_sha: other })), /no readable and complete list/],
    ['gets no answer', undefined, /GitHub gave no answer/],
  ]) {
    test(`runs refuses when ${workflow} ${name}`, (t) => stops(execute(t, ['runs'], { ...green(), [question(workflow)]: answer }), says));
  }
}

const first = REQUIRED[0];
for (const [name, answer] of Object.entries({
  'a green run after a red one': list(run(first, { run_number: 8 }), run(first, { conclusion: 'failure' })),
  'a red run of a pull request beside a green push': list(run(first), run(first, { run_number: 8, event: 'pull_request', conclusion: 'failure' })),
})) {
  test('runs accepts ' + name, (t) => {
    const result = execute(t, ['runs'], { ...green(), [question(first)]: answer });
    assert.equal(result.status, 0, result.stderr);
  });
}

for (const [name, answer, says] of [
  ['a red run after a green one', list(run(first), run(first, { run_number: 8, conclusion: 'failure' })), /ended with failure/],
  ['a red run after a green one, listed first', list(run(first, { run_number: 8, conclusion: 'failure' }), run(first)), /ended with failure/],
  ['a run still going beside a green one', list(run(first), run(first, { run_number: 8, status: 'queued', conclusion: null })), /has not finished/],
  ['an older run still going', list(run(first), run(first, { run_number: 6, status: 'in_progress', conclusion: null })), /has not finished/],
  ['a red push behind a green run by hand', list(run(first, { conclusion: 'failure' }), run(first, { run_number: 8, event: 'workflow_dispatch' })), /ended with failure/],
  ['a red run by hand after a green push', list(run(first), run(first, { run_number: 8, event: 'workflow_dispatch', conclusion: 'failure' })), /ended with failure/],
  ['only a run of a pull request', list(run(first, { event: 'pull_request' })), /has not run for a push/],
  ['a run without a result', list(run(first, { conclusion: null })), /ended with null/],
  ['a skipped run', list(run(first, { conclusion: 'skipped' })), /ended with skipped/],
  ['a run of another workflow', list(run('other.yml')), /no readable and complete list/],
  ['a list that is not whole', { total_count: 101, workflow_runs: [run(first)] }, /no readable and complete list/],
  ['a run without a number', list(run(first, { run_number: undefined })), /no readable and complete list/],
  ['no list', { total_count: 0 }, /no readable and complete list/],
  ['an answer that is no JSON', '<html>', /GitHub gave no answer/],
]) {
  test('runs refuses ' + name, (t) => stops(execute(t, ['runs'], { ...green(), [question(first)]: answer }), says));
}

// The tag and its message.
const ref = 'repos/owner/name/git/ref/tags/v0.156.3', tagged = `repos/owner/name/git/tags/${object}`;
const message = 'No breaking changes.\n\nUmlauts: \u00e4\u00f6, a "quote", $(date) and `date`.\nnotes=other\n';
const tag = { sha: object, tag: 'v0.156.3', message, object: { type: 'commit', sha } };
const answers = { [ref]: { ref: 'refs/tags/v0.156.3', object: { type: 'tag', sha: object } }, [tagged]: tag };
const encoded = Buffer.from(message, 'utf8').toString('base64');

test('tag writes the message and hands it on with the tag object', (t) => {
  const result = execute(t, ['tag', 'FILE'], answers);
  assert.equal(result.status, 0, result.stderr);
  assert.equal(result.notes, message);
  assert.equal(result.output, `object=${object}\nnotes=${encoded}\n`);
});

for (const [name, changed, says] of [
  ['a lightweight tag', { [ref]: { ref: 'refs/tags/v0.156.3', object: { type: 'commit', sha } } }, /lightweight tag/],
  ['a tag of another commit', { [tagged]: { ...tag, object: { type: 'commit', sha: other } } }, /names another commit/],
  ['a tag of a tag', { [tagged]: { ...tag, object: { type: 'tag', sha } } }, /names another commit/],
  ['an empty message', { [tagged]: { ...tag, message: ' \n' } }, /empty annotation/],
  ['another tag than asked for', { [tagged]: { ...tag, tag: 'v0.1.1' } }, /no readable answer/],
  ['a list of tags', { [ref]: [{ ref: 'refs/tags/v0.156.30' }] }, /no readable answer/],
  ['no answer about the tag', { [ref]: undefined }, /GitHub gave no answer/],
  ['no answer about its message', { [tagged]: undefined }, /GitHub gave no answer/],
]) {
  test('tag refuses ' + name, (t) => stops(execute(t, ['tag', 'FILE'], { ...answers, ...changed }), says));
  test('confirm refuses ' + name, (t) => stops(execute(t, ['confirm', 'FILE'], { ...answers, ...changed }, { TAG_OBJECT: object, NOTES: encoded }), says));
}

test('confirm writes the message that was handed on', (t) => {
  const result = execute(t, ['confirm', 'FILE'], answers, { TAG_OBJECT: object, NOTES: encoded });
  assert.equal(result.status, 0, result.stderr);
  assert.equal(result.notes, message);
});

test('confirm refuses a tag that was moved, also to the same commit', (t) => {
  const moved = { [ref]: { ref: 'refs/tags/v0.156.3', object: { type: 'tag', sha: other } }, [`repos/owner/name/git/tags/${other}`]: { ...tag, sha: other, message: 'Other notes.\n' } };
  stops(execute(t, ['confirm', 'FILE'], moved, { TAG_OBJECT: object, NOTES: encoded }), /was changed after its notes were read/);
});

for (const [name, env, says] of [
  ['no tag object', { TAG_OBJECT: '', NOTES: encoded }, /TAG_OBJECT is missing/],
  ['no notes', { TAG_OBJECT: object, NOTES: '' }, /not handed on whole/],
  ['notes cut off', { TAG_OBJECT: object, NOTES: encoded.slice(0, -3) }, /not handed on whole/],
]) {
  test('confirm refuses ' + name, (t) => stops(execute(t, ['confirm', 'FILE'], answers, env), says));
}

// How it is called.
for (const args of [[], ['all'], ['commit', 'FILE'], ['runs', 'FILE'], ['tag'], ['confirm'], ['tag', 'FILE', 'more']]) {
  test(`refuses the call "${args.join(' ')}"`, (t) => {
    const result = execute(t, args, { ...answers, ...green(), [compare('main')]: on() });
    stops(result, /Usage/);
    assert.deepEqual(result.asked, []);
  });
}

for (const env of [{ GITHUB_SHA: '' }, { GITHUB_SHA: 'main' }, { GITHUB_REPOSITORY: '' }, { GITHUB_REPOSITORY: 'owner' }]) {
  test('refuses ' + JSON.stringify(env) + ' and asks nothing', (t) => {
    const result = execute(t, ['commit'], { [compare('main')]: on() }, env);
    stops(result, /is missing or not readable/);
    assert.deepEqual(result.asked, []);
  });
}
