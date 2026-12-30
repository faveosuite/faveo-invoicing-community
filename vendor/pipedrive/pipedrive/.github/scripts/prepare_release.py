#!/usr/bin/env python3
"""Prepare a release on the PR branch checked out in the current directory.

Computes the version (latest X.Y.Z tag + bump), moves the CHANGELOG Unreleased notes
under it and, on a major, bumps the SDK user agent. Writes VERSION=X.Y.Z to
$GITHUB_OUTPUT and $GITHUB_ENV when they are set.

The release workflow runs it from its master checkout, with the PR checkout as the
working directory. Python 3 standard library only.

Usage: prepare_release.py major|minor|patch
"""

import datetime
import glob
import os
import re
import subprocess
import sys

CHANGELOG = "CHANGELOG.md"
CONFIGURATION_FILES = "lib/versions/*/Configuration.php"
DEFAULT_REPOSITORY = "pipedrive/client-php"
BUMPS = ("major", "minor", "patch")

# A release tag: exactly three dot-separated numbers, e.g. "19.2.1".
VERSION_TAG = re.compile(r"^[0-9]+\.[0-9]+\.[0-9]+$")
# The heading of the unreleased notes: "## [Unreleased]".
UNRELEASED_HEADING = re.compile(r"^## \[Unreleased\]")
# A released version heading, e.g. "## [19.2.1](https://...) (2026-11-06)". Group 1 is the version.
VERSION_HEADING = re.compile(r"^## \[([0-9]+\.[0-9]+\.[0-9]+)\]")
# Any "## [...]" heading: it ends the section above it.
ANY_HEADING = re.compile(r"^## \[")
# A note line in the CHANGELOG: it starts with "- ".
NOTE = re.compile(r"^- ")
# The SDK user agent, e.g. "Pipedrive-SDK-PHP-19.x".
USER_AGENT = re.compile(r"Pipedrive-SDK-PHP-[0-9]+\.x")


def fail(reason):
    """Print a GitHub Actions error annotation and exit with status 1."""
    print(f"::error::{reason}", flush=True)
    sys.exit(1)


def git(*args):
    """Run a git command and return its completed process (output captured as text)."""
    return subprocess.run(["git", *args], capture_output=True, text=True)


def read_lines(path):
    """Return the lines of a text file without their trailing newlines, bytes kept as-is."""
    with open(path, encoding="utf-8", errors="surrogateescape", newline="") as handle:
        lines = handle.read().split("\n")
    if lines[-1] == "":
        lines.pop()  # the file ends with a newline (or is empty)
    return lines


def write_lines(path, lines):
    """Write lines to an existing file, each followed by a newline, keeping its permissions."""
    with open(path, "w", encoding="utf-8", errors="surrogateescape", newline="") as handle:
        handle.write("".join(line + "\n" for line in lines))


def is_blank(line):
    """True for an empty line or one made only of spaces and tabs."""
    return line.strip(" \t") == ""


def require_regular_file(path):
    """Fail unless path is a regular file and not a symlink."""
    if not os.path.isfile(path) or os.path.islink(path):
        fail(f"{path} is not a regular file")


def latest_tag():
    """Return the highest X.Y.Z tag in the repository, or fail if there is none."""
    result = git("tag", "--list")
    if result.returncode != 0:
        fail(f"git tag --list failed: {result.stderr.strip()}")
    tags = [tag for tag in result.stdout.splitlines() if VERSION_TAG.match(tag)]
    if not tags:
        fail("No X.Y.Z tag found")
    return max(tags, key=lambda tag: tuple(int(part) for part in tag.split(".")))


def next_version(latest, bump):
    """Return the version after latest for a major, minor or patch bump."""
    major, minor, patch = (int(part) for part in latest.split("."))
    if bump == "major":
        return f"{major + 1}.0.0"
    if bump == "minor":
        return f"{major}.{minor + 1}.0"
    if bump == "patch":
        return f"{major}.{minor}.{patch + 1}"
    fail(f"Unknown bump '{bump}', expected major, minor or patch")


def tag_exists(version):
    """True if the tag already exists in the repository."""
    return git("rev-parse", "-q", "--verify", f"refs/tags/{version}").returncode == 0


def newest_heading_version(lines):
    """Return the version of the first "## [X.Y.Z]" heading, or "" if there is none."""
    for line in lines:
        match = VERSION_HEADING.match(line)
        if match:
            return match.group(1)
    return ""


def unreleased_notes(lines):
    """Return the non-blank lines between "## [Unreleased]" and the next "## [" heading."""
    notes = []
    inside = False
    for line in lines:
        if UNRELEASED_HEADING.match(line):
            inside = True
        elif ANY_HEADING.match(line):
            inside = False
        elif inside and not is_blank(line):
            notes.append(line)
    return notes


def repeated_notes(lines):
    """Return the released "- " lines that Unreleased repeats, as "- X.Y.Z: <note>".

    Bot PRs carry the notes of earlier bot PRs, so the same line can already sit under a
    released version. Each repeated line is listed once, under the first version it is in.
    """
    section = ""  # "Unreleased", a version, or "" before the first heading
    unreleased = set()
    listed = set()
    repeated = []
    for line in lines:
        version_match = VERSION_HEADING.match(line)
        if UNRELEASED_HEADING.match(line):
            section = "Unreleased"
        elif version_match:
            section = version_match.group(1)
        elif NOTE.match(line):
            if section == "Unreleased":
                unreleased.add(line)
            elif section and line in unreleased and line not in listed:
                listed.add(line)
                repeated.append(f"- {section}: {line[2:]}")
    return repeated


def release_heading(latest, version):
    """Return the CHANGELOG heading of the release, in the format of the manual releases."""
    repository = os.environ.get("GITHUB_REPOSITORY") or DEFAULT_REPOSITORY
    today = datetime.datetime.now(datetime.timezone.utc).strftime("%Y-%m-%d")
    return f"## [{version}](https://github.com/{repository}/compare/{latest}...{version}) ({today})"


def release_changelog(lines, heading):
    """Return the CHANGELOG lines with the release heading right above the Unreleased notes.

    The result keeps "## [Unreleased]", then a blank line, then the heading. Blank lines
    between "## [Unreleased]" and the first note are dropped.
    """
    result = []
    inserted = False
    skipping_blanks = False
    for line in lines:
        if not inserted and UNRELEASED_HEADING.match(line):
            result.extend([line, "", heading])
            inserted = True
            skipping_blanks = True
        elif skipping_blanks and is_blank(line):
            continue
        else:
            skipping_blanks = False
            result.append(line)
    return result


def prepare_changelog(latest, version):
    """Move the Unreleased notes under the release heading, or leave a prepared file as is."""
    require_regular_file(CHANGELOG)
    lines = read_lines(CHANGELOG)
    newest = newest_heading_version(lines)
    notes = unreleased_notes(lines)

    # A retry after the release commit was pushed: the heading is there and Unreleased is empty.
    if newest == version and not notes:
        print(f"{CHANGELOG} already has {version} (a retry), leaving it unchanged")
        return

    if newest != latest:
        fail(f"Newest {CHANGELOG} version is {newest}, expected {latest}")
    if not notes:
        fail(f"Nothing to release: ## [Unreleased] in {CHANGELOG} is empty")
    repeated = repeated_notes(lines)
    if repeated:
        print("\n".join(repeated))
        fail(
            "## [Unreleased] repeats notes of released versions (listed above). "
            "Remove them on the PR branch, then re-label the PR"
        )
    write_lines(CHANGELOG, release_changelog(lines, release_heading(latest, version)))


def bump_user_agent(version):
    """Set "Pipedrive-SDK-PHP-N.x" to the new major in every Configuration.php file."""
    files = sorted(glob.glob(CONFIGURATION_FILES))
    if not files:
        fail(f"No {CONFIGURATION_FILES} found")
    new_agent = f"Pipedrive-SDK-PHP-{version.split('.')[0]}.x"
    for path in files:
        require_regular_file(path)
        with open(path, encoding="utf-8", errors="surrogateescape", newline="") as handle:
            text = handle.read()
        if not USER_AGENT.search(text):
            fail(f"No user agent in {path}")
        with open(path, "w", encoding="utf-8", errors="surrogateescape", newline="") as handle:
            handle.write(USER_AGENT.sub(new_agent, text))


def write_github_variables(version):
    """Append VERSION=X.Y.Z to $GITHUB_OUTPUT and $GITHUB_ENV when they are set."""
    for name in ("GITHUB_OUTPUT", "GITHUB_ENV"):
        path = os.environ.get(name)
        if path:
            with open(path, "a", encoding="utf-8") as handle:
                handle.write(f"VERSION={version}\n")


def main():
    """Compute the version, edit the files, show the diff and export VERSION."""
    bump = sys.argv[1] if len(sys.argv) > 1 else ""
    if bump not in BUMPS:
        fail(f"Unknown bump '{bump}', expected major, minor or patch")

    latest = latest_tag()
    version = next_version(latest, bump)
    if tag_exists(version):
        fail(f"Tag {version} already exists")
    print(f"Latest tag {latest}, {bump} bump: releasing {version}", flush=True)

    prepare_changelog(latest, version)
    if bump == "major":
        bump_user_agent(version)

    sys.stdout.flush()
    subprocess.run(["git", "--no-pager", "diff"], check=True)
    write_github_variables(version)


if __name__ == "__main__":
    main()
