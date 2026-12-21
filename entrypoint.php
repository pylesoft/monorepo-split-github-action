<?php

declare(strict_types=1);

use Symplify\MonorepoSplit\Config;
use Symplify\MonorepoSplit\ConfigFactory;
use Symplify\MonorepoSplit\Exception\ConfigurationException;

require_once __DIR__ . '/src/autoload.php';

note('Resolving configuration...');

$configFactory = new ConfigFactory();
try {
    $config = $configFactory->create(getenv());
} catch (ConfigurationException $configurationException) {
    error($configurationException->getMessage());
    // The container smoke check starts the image without any action inputs.
    exit(getenv('INPUT_PACKAGE_DIRECTORY') === false && getenv('PACKAGE_DIRECTORY') === false ? 0 : 1);
}

$branch = (string) $config->getBranch();
$tag = $config->getTag();
if ($branch === '' || str_starts_with($branch, '-') || $branch === 'HEAD') {
    error('Invalid branch');
    exit(1);
}

exec_or_fail('git check-ref-format ' . escapeshellarg('refs/heads/' . $branch), 'Invalid branch');
if ($tag !== null && $tag !== '') {
    exec_or_fail('git check-ref-format ' . escapeshellarg('refs/tags/' . $tag), 'Invalid tag');
}

$baseDir = getcwd();
$cloneDirectory = sys_get_temp_dir() . '/monorepo_split/clone_directory';
$buildDirectory = sys_get_temp_dir() . '/monorepo_split/build_directory';
$repository = 'https://' . $config->getGitRepository();
setupGitCredentials($config, $repository);

note('Cloning the destination repository');
exec_or_fail('git clone -- ' . escapeshellarg($repository) . ' ' . escapeshellarg($cloneDirectory), 'Clone failed');
chdir($cloneDirectory);

$remoteRef = 'refs/remotes/origin/' . $branch;
exec('git show-ref --verify --quiet ' . escapeshellarg($remoteRef), $output, $status);
if ($status === 0) {
    exec_or_fail('git checkout -B ' . escapeshellarg($branch) . ' ' . escapeshellarg($remoteRef), 'Checkout failed');
} elseif ($status === 1) {
    exec_or_fail('git checkout -b ' . escapeshellarg($branch), 'Branch creation failed');
    pushBranch($branch);
} else {
    error('Cannot check destination branch');
    exit($status);
}

// While we're in the cloned repository folder, retrieve the commit hash of the last tag,
// and the most recent commit hash, for later use to determine if a new tag should be pushed
$lastTag = getLatestTag();
$latestTagCommitHash = $lastTag ? getTagCommitHash($lastTag) : '';
$latestCommitHash = getLatestCommitHash();

chdir($baseDir);

// Copy only the Git metadata so deleted package files disappear from the next commit.
if (! mkdir($buildDirectory, 0700, true)) {
    error('Cannot create a clean build directory');
    exit(1);
}

$package = $config->getPackageDirectory();
if (file_exists($package . '/.git') || is_link($package . '/.git')) {
    error('The package must not contain a Git directory');
    exit(1);
}

exec_or_fail('cp -r -- ' . escapeshellarg($cloneDirectory . '/.git') . ' ' . escapeshellarg($buildDirectory), 'Cannot copy Git metadata');
exec_or_fail('cp -ra -- ' . escapeshellarg($package . '/.') . ' ' . escapeshellarg($buildDirectory), 'Cannot copy package');

note('Files that will be pushed');

list_directory_files($buildDirectory);
setSafeDirectory($buildDirectory);

// WARNING! this function happen before we change directory
// if we do this in split repository, the original hash is missing there and it will fail
$commitMessage = createCommitMessage($config->getCommitHash());


chdir($buildDirectory);


// avoids doing the git commit failing if there are no changes to be commit, see https://stackoverflow.com/a/8123841/1348344
exec_with_output_print('git status');

// "status --porcelain" retrieves all modified files, no matter if they are newly created or not,
// when "diff-index --quiet HEAD" only checks files that were already present in the project.
exec('git status --porcelain', $changedFiles, $status);
if ($status !== 0) {
    error('Cannot inspect package changes');
    exit($status);
}

// $changedFiles is an array that contains the list of modified files, and is empty if there are no changes.

if ($changedFiles) {
    note('Adding git commit');

    exec_or_fail('git add .', 'Cannot stage the package');

    $message = sprintf('Pushing git commit with "%s" message to "%s"', $commitMessage, $config->getBranch());
    note($message);

    exec_or_fail('git commit --message ' . escapeshellarg($commitMessage), 'Failed to commit the split package');
    pushBranch($branch);

    // Update last commit hash since we just pushed a new commit
    $latestCommitHash = getLatestCommitHash();
} else {
    note('No files to change');
}


// push tag if present
if ($tag !== null && $tag !== '') {
    $changeBetweenLastTag = $latestCommitHash !== $latestTagCommitHash;
    if (! $changeBetweenLastTag && is_patch($tag)) {
        note('No change since last tag, skipping patch tag');
    } else {
        $message = sprintf('Publishing "%s"', $config->getTag());
        note($message);

        exec_or_fail('git tag -m ' . escapeshellarg($message) . ' -- ' . escapeshellarg($tag), 'Tag creation failed');
        exec_or_fail('git push --quiet origin ' . escapeshellarg('refs/tags/' . $tag), 'Tag push failed');
    }
}


chdir($baseDir);

function setSafeDirectory(string $directoryFullPath): void
{
    exec('git config --global --add safe.directory ' . escapeshellarg($directoryFullPath));
}

function createCommitMessage(string $commitSha): string
{
    exec('git show -s --format=%B --end-of-options ' . escapeshellarg($commitSha) . ' --', $outputLines);
    return $outputLines[0] ?? '';
}


function note(string $message): void
{
    echo PHP_EOL . PHP_EOL . "\033[0;33m[NOTE] " . $message . "\033[0m" . PHP_EOL . PHP_EOL;
}

function error(string $message): void
{
    echo PHP_EOL . PHP_EOL . "\033[0;31m[ERROR] " . $message . "\033[0m" . PHP_EOL . PHP_EOL;
}




function list_directory_files(string $directory): void
{
    exec_with_output_print('ls -la ' . $directory);
}


/********************* helper functions *********************/

function pushBranch(string $branch): void
{
    exec_or_fail('git push --quiet origin ' . escapeshellarg('HEAD:refs/heads/' . $branch), 'Branch push failed');
}

/**
 * Stops the action when the command fails, so a split that publishes nothing never reports success.
 */
function exec_or_fail(string $commandLine, string $failureMessage): void
{
    exec($commandLine . ' 2>&1', $outputLines, $exitCode);
    if ($outputLines !== []) {
        echo implode(PHP_EOL, $outputLines) . PHP_EOL;
    }

    if ($exitCode !== 0) {
        error($failureMessage);
        exit($exitCode);
    }
}


function exec_with_output_print(string $commandLine): void
{
    exec($commandLine, $outputLines);
    echo implode(PHP_EOL, $outputLines);
}


function setupGitCredentials(Config $config, string $repository): void
{
    // Git reads the password only for this HTTPS destination. Never put it in a URL or command.
    $token = $config->getAccessToken();
    $gitlab = str_starts_with($token, 'oauth2:');
    $password = $gitlab ? substr($token, 7) : $token;
    if ($password === '' || strpbrk($password, "\r\n") !== false) {
        error('Invalid repository credential');
        exit(1);
    }

    putenv('SPLIT_USERNAME=' . ($gitlab ? 'oauth2' : 'x-access-token'));
    putenv('SPLIT_PASSWORD=' . $password);
    putenv('GIT_TERMINAL_PROMPT=0');
    putenv('GIT_CONFIG_COUNT=3');
    putenv('GIT_CONFIG_KEY_0=credential.helper');
    putenv('GIT_CONFIG_VALUE_0=');
    putenv('GIT_CONFIG_KEY_1=credential.useHttpPath');
    putenv('GIT_CONFIG_VALUE_1=true');
    putenv('GIT_CONFIG_KEY_2=credential.' . $repository . '.helper');
    putenv(
        <<<'HELPER'
GIT_CONFIG_VALUE_2=!f() { if test "$1" = get; then printf 'username=%s\npassword=%s\n' "$SPLIT_USERNAME" "$SPLIT_PASSWORD"; fi; }; f
HELPER
    );

    if ($config->getUserName()) {
        exec('git config --global user.name ' . escapeshellarg($config->getUserName()));
    }

    if ($config->getUserEmail()) {
        exec('git config --global user.email ' . escapeshellarg($config->getUserEmail()));
    }
}

/********************* tag-related helper functions *********************/

function is_patch(string $version): bool
{
    $version = explode('.', $version);
    if (count($version) !== 3) {
        return false;
    }

    if ($version[1] === '0' && $version[2] === '0') {
        return false; // major version
    }

    if ($version[2] === '0') {
        return false;  // minor version
    }

    return true;
}

function getLatestTag(): string
{
    exec('git describe --tags --abbrev=0', $outputLines);

    return $outputLines[0] ?? '';
}

function getTagCommitHash(string $tag): string
{
    exec('git rev-list -n 1 ' . escapeshellarg('refs/tags/' . $tag) . ' --', $outputLines);

    return $outputLines[0] ?? '';
}

function getLatestCommitHash(): string
{
    exec('git rev-parse HEAD', $outputLines);

    return $outputLines[0] ?? '';
}
