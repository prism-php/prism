// What publish.yml asks GitHub about a release. Each question ends with 0 only
// for the one answer it accepts. Another answer, one that cannot be read, or
// none ends with 1, and the release stops.
//
//   release-guard.mjs commit          the tagged commit is on main or on the release branch of the tag's version
//   release-guard.mjs runs            every workflow in REQUIRED is green for exactly this commit
//   release-guard.mjs tag <file>      reads the tag once; its message goes to <file> and to the job's outputs
//   release-guard.mjs confirm <file>  the tag is still the one that was read; writes the message handed on
//
// Packagist has a version the moment its tag is pushed, so publish.yml can only
// withhold the GitHub release. `commit` and `runs` need no tag: ask both by hand
// BEFORE it is pushed, with the full id of the commit and the name the tag will have:
//
//   export GITHUB_REPOSITORY=Particle-Academy/prism GITHUB_SHA=<commit> GITHUB_REF_NAME=v0.156.3
//   node .github/scripts/release-guard.mjs commit && node .github/scripts/release-guard.mjs runs
import { appendFileSync, writeFileSync } from 'node:fs';
import { execFileSync } from 'node:child_process';
import { Buffer } from 'node:buffer';
import { pathToFileURL } from 'node:url';
import process from 'node:process';
import console from 'node:console';

/** The workflows that have to be green before a publish. All of them run for a push to main and to a release branch. */
export const REQUIRED = ['tests.yml', 'factcheck.yml', 'formatting.yml', 'phpstan.yml', 'require-checker.yml'];

/**
 * The others, and why no release waits for them. A test compares both lists
 * with the folder. GitHub's code scan has no file there and does not run for a
 * push to a release branch, so its result is read by hand before the tag.
 */
export const NOT_REQUIRED = {
  'property-nightly.yml': 'Runs by the clock and by hand only, so no push of a commit would ever start it.',
  'publish.yml': 'Is the workflow that asks.',
};

const SHA = /^[0-9a-f]{40}$/;
const TAG = /^v[0-9A-Za-z.-]+$/;
const LIMIT = 100;

/** Whether the branch of a comparison `sha...branch` holds the commit. */
export function holds(sha, comparison) {
  if (!['ahead', 'identical', 'behind', 'diverged'].includes(comparison?.status) || comparison.base_commit?.sha !== sha || !SHA.test(comparison.merge_base_commit?.sha ?? '')) {
    throw new Error('GitHub gave no readable answer about the branch; refusing to publish.');
  }

  return ['ahead', 'identical'].includes(comparison.status) && comparison.merge_base_commit.sha === sha;
}

/** What the name of a release branch of this package starts with. Nothing else is accepted. */
export const PREFIX = '';

/** The one release branch a tag belongs to, made from its own version: 0.156.x for v0.156.3. */
export function releaseBranch(tag) {
  const match = /^v(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)(?:-[0-9A-Za-z.-]+)?$/.exec(tag);
  if (!match) throw new Error(`${tag} is no version tag like v1.2.3; refusing to publish.`);

  return `${PREFIX}${match[1]}.${match[2]}.x`;
}

/**
 * Refuses unless `workflow` is green for `sha`. Runs of a pull request do not
 * count: they test a merge with the base branch, not this commit. Of the
 * others there has to be one for a push, none may be unfinished, and the
 * newest of all and the newest for a push have to be green.
 */
export function assertGreen(workflow, sha, answer) {
  const runs = answer?.workflow_runs;
  const readable = Array.isArray(runs) && answer.total_count === runs.length
    && runs.every((run) => run?.head_sha === sha && run.path === `.github/workflows/${workflow}` && Number.isInteger(run.run_number) && typeof run.event === 'string' && typeof run.status === 'string');
  if (!readable) throw new Error(`GitHub gave no readable and complete list of the ${workflow} runs for ${sha}; refusing to publish.`);

  const own = runs.filter((run) => run.event !== 'pull_request');
  const pushed = own.filter((run) => run.event === 'push');
  if (pushed.length === 0) throw new Error(`${workflow} has not run for a push of ${sha}; refusing to publish.`);
  if (own.some((run) => run.status !== 'completed')) throw new Error(`${workflow} has not finished for ${sha}; refusing to publish. Run this job again when it has.`);
  for (const group of [own, pushed]) {
    const newest = group.reduce((a, b) => (b.run_number > a.run_number ? b : a));
    if (newest.conclusion !== 'success') throw new Error(`The newest ${workflow} run for ${sha} ended with ${String(newest.conclusion)}, not success; refusing to publish.`);
  }
}

/** The id of the tag object a ref names. A lightweight tag names a commit and carries no notes. */
export function tagObject(name, ref) {
  if (ref?.ref !== `refs/tags/${name}` || !SHA.test(ref.object?.sha ?? '')) throw new Error(`GitHub gave no readable answer about the tag ${name}; refusing to publish.`);
  if (ref.object.type !== 'tag') throw new Error(`${name} is a lightweight tag, so it carries no notes. Tag with 'git tag -a' -- the message IS the release notes.`);

  return ref.object.sha;
}

/** The message of a tag object, which has to name the commit this workflow runs for. */
export function tagMessage(name, object, sha, tag) {
  if (tag?.sha !== object || tag.tag !== name || typeof tag.message !== 'string') throw new Error(`GitHub gave no readable answer about the tag ${name}; refusing to publish.`);
  if (tag.object?.type !== 'commit' || tag.object.sha !== sha) throw new Error(`${name} names another commit than ${sha}, the one this workflow runs for.`);
  if (tag.message.trim() === '') throw new Error(`${name} has an empty annotation.`);

  return tag.message.endsWith('\n') ? tag.message : `${tag.message}\n`;
}

/** The message as an earlier job handed it on, in base64. */
export function handedOn(text) {
  const bytes = Buffer.from(text ?? '', 'base64');
  if (bytes.toString('base64') !== text || bytes.toString('utf8').trim() === '') throw new Error('The release notes were not handed on whole; no release is created.');

  return bytes.toString('utf8');
}

function github(endpoint) {
  try {
    return JSON.parse(execFileSync('gh', ['api', '--method', 'GET', '-H', 'Cache-Control: no-cache', endpoint], { encoding: 'utf8', timeout: 60_000, maxBuffer: 64 * 1024 * 1024, stdio: ['ignore', 'pipe', 'pipe'], windowsHide: true }));
  } catch {
    throw new Error('GitHub gave no answer; refusing to continue.');
  }
}

/** A variable of the workflow, or a stop: no question is asked about a value that is not one. */
function given(name, form) {
  const value = process.env[name] ?? '';
  if (!form.test(value)) throw new Error(`${name} is missing or not readable; refusing to continue.`);

  return value;
}

function main() {
  const [mode, file, ...more] = process.argv.slice(2);
  const writes = ['tag', 'confirm'].includes(mode);
  if ((!writes && !['commit', 'runs'].includes(mode)) || writes !== (file !== undefined) || more.length > 0) throw new Error('Usage: release-guard.mjs commit | runs | tag <file> | confirm <file>');
  const sha = given('GITHUB_SHA', SHA);
  const repo = `repos/${given('GITHUB_REPOSITORY', /^[\w.-]+\/[\w.-]+$/)}`;

  if (mode === 'commit') {
    const branches = ['main', releaseBranch(given('GITHUB_REF_NAME', TAG))];
    const found = branches.find((branch) => holds(sha, github(`${repo}/compare/${sha}...${branch}`)));
    if (found === undefined) throw new Error(`${sha} is neither on ${branches.join(' nor on ')}; refusing to publish.`);
    console.log(`${sha} is on ${found}.`);
  }

  if (mode === 'runs') {
    for (const workflow of REQUIRED) {
      assertGreen(workflow, sha, github(`${repo}/actions/workflows/${workflow}/runs?head_sha=${sha}&per_page=${LIMIT}`));
      console.log(`${workflow} is green for ${sha}.`);
    }
  }

  if (writes) {
    const name = given('GITHUB_REF_NAME', TAG);
    const object = tagObject(name, github(`${repo}/git/ref/tags/${name}`));
    if (mode === 'confirm' && object !== given('TAG_OBJECT', SHA)) throw new Error(`${name} was changed after its notes were read; no release is created.`);
    const message = tagMessage(name, object, sha, github(`${repo}/git/tags/${object}`));
    if (mode === 'confirm') {
      writeFileSync(file, handedOn(process.env.NOTES));
      console.log(`${name} is still tag object ${object}, of commit ${sha}.`);
    } else {
      const output = given('GITHUB_OUTPUT', /./);
      writeFileSync(file, message);
      appendFileSync(output, `object=${object}\nnotes=${Buffer.from(message, 'utf8').toString('base64')}\n`);
      console.log(`${name} is tag object ${object}, of commit ${sha}.`);
    }
  }
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
  try { main(); } catch (error) { console.error(`::error::${error.message}`); process.exitCode = 1; }
}
