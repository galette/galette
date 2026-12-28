#!/usr/bin/env bash
#
# This file is part of Galette (https://galette.eu).
# SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
# SPDX-License-Identifier: GPL-3.0-or-later
#
# The steps of the release workflow (.github/workflows/release.yml), one per
# sub-command. Each one can run again: what is done already is recognised and
# left alone, so a failed run is resumed from the step that failed.
#
#   draft    create the draft release, or refresh its archive and notes
#   doc      complete and merge the documentation pull request, publish it
#   release  publish the draft release
#   advisories  publish the draft security advisories fixed by the version
#   site     complete and merge the website pull request
#   docker   ask the Docker repository for its own release
#   roadmap  move the Done cards of the version to Released
#
# Environment: VERSION; GH_TOKEN (the workflow token for draft and release,
# the advisories bot one for advisories, the release bot one for the others); OWNER, the organisation; WEBSITE_REPO,
# DOC_REPO, DOCKER_REPO (owner/name); PROJECT_NUMBER; BOT_SLUG, the release
# bot, for the commits; ARCHIVE and NOTES for draft; DOC_URL, the published
# changelog of the documentation; REHEARSAL, true outside galette/galette
# to rehearse a release with copies of the repositories; ADVISORIES_DRY_RUN,
# true to count the advisories without publishing them.
#

# GraphQL queries are single-quoted on purpose: $variables are theirs.
# shellcheck disable=SC2016

set -euo pipefail

fail() {
    echo "::error::$*"
    exit 1
}

notice() {
    echo "::notice::$*"
}

[[ ${VERSION:-} =~ ^([0-9]+)\.([0-9]+)\.([0-9]+)$ ]] || fail "'${VERSION:-}' is not an X.Y.Z version"
MAJOR="${BASH_REMATCH[1]}"
MINOR="${BASH_REMATCH[2]}"
PATCH="${BASH_REMATCH[3]}"
MAINT="$MAJOR.$MINOR.x"
ARCHIVE_NAME="galette-$VERSION.tar.bz2"
LABEL="release:$VERSION"
WORK="${RUNNER_TEMP:-/tmp}/release-$VERSION"
mkdir -p "$WORK"

# A rehearsal publishes nothing anybody can reach: no documentation, website
# nor download goes online, there is nothing to wait for.
REHEARSAL="${REHEARSAL:-false}"
if [[ $REHEARSAL == true && ${GITHUB_REPOSITORY:-} == galette/galette ]]; then
    fail "RELEASE_REHEARSAL is set on galette/galette: a real release cannot be a rehearsal"
fi

# Wait until a URL answers 200 (after redirections), and its body holds a
# string when one is given. wait_for <url> <minutes> [<string>]
wait_for() {
    local url="$1" minutes="$2" needle="${3:-}" deadline body
    if [[ $REHEARSAL == true ]]; then
        notice "rehearsal: $url is not waited for"
        return 0
    fi
    deadline=$((SECONDS + minutes * 60))
    while :; do
        if body="$(curl -fsSL --max-time 30 "$url" 2>/dev/null)"; then
            if [[ -z $needle ]] || grep -qF -- "$needle" <<<"$body"; then
                echo "$url is online${needle:+, with $needle}."
                return 0
            fi
        fi
        if ((SECONDS >= deadline)); then
            return 1
        fi
        sleep 30
    done
}

# Commits are signed off by the release bot, as GitHub shows its account.
git_identity() {
    local dir="$1" id
    [[ -n ${BOT_SLUG:-} ]] || fail "BOT_SLUG is not set"
    id="$(gh api "users/${BOT_SLUG}%5Bbot%5D" --jq .id)" || fail "cannot read the account of ${BOT_SLUG}[bot]"
    git -C "$dir" config user.name "${BOT_SLUG}[bot]"
    git -C "$dir" config user.email "${id}+${BOT_SLUG}[bot]@users.noreply.github.com"
}

# The pull request labelled release:<version> on a repository: sets PR_NUMBER,
# PR_STATE (OPEN or MERGED), PR_BASE, PR_HEAD.
find_pr() {
    local repo="$1" json merged open
    json="$(gh pr list --repo "$repo" --label "$LABEL" --state all \
        --json number,state,baseRefName,headRefName,isCrossRepository)" \
        || fail "cannot list the pull requests of $repo"
    merged="$(jq -c '[.[] | select(.state == "MERGED")]' <<<"$json")"
    open="$(jq -c '[.[] | select(.state == "OPEN")]' <<<"$json")"
    if [[ $(jq length <<<"$merged") -ge 1 ]]; then
        json="$(jq -c '.[0]' <<<"$merged")"
    elif [[ $(jq length <<<"$open") -eq 1 ]]; then
        json="$(jq -c '.[0]' <<<"$open")"
    elif [[ $(jq length <<<"$open") -gt 1 ]]; then
        fail "several open pull requests are labelled $LABEL on $repo: keep one"
    else
        fail "no pull request labelled $LABEL on $repo: open one, then run this step again"
    fi
    [[ $(jq -r .isCrossRepository <<<"$json") == false ]] \
        || fail "$repo#$(jq -r .number <<<"$json") comes from a fork: the release bot cannot push to it"
    PR_NUMBER="$(jq -r .number <<<"$json")"
    PR_STATE="$(jq -r .state <<<"$json")"
    PR_BASE="$(jq -r .baseRefName <<<"$json")"
    PR_HEAD="$(jq -r .headRefName <<<"$json")"
}

# Wait for the checks of a pull request. A repository without any check
# (the documentation has none of its own) is not an error.
wait_checks() {
    local repo="$1" number="$2" output status
    # checks register a few seconds after a push
    sleep 20
    set +e
    output="$(gh pr checks "$number" --repo "$repo" --watch --fail-fast --interval 30 2>&1)"
    status=$?
    set -e
    printf '%s\n' "$output"
    if [[ $status -ne 0 ]]; then
        if grep -q "no checks reported" <<<"$output"; then
            echo "No checks on $repo#$number."
            return 0
        fi
        fail "the checks of $repo#$number failed: fix them on its branch, then run this step again"
    fi
}

# Complete a labelled pull request with the version bump, wait for its
# checks, merge it. complete_pr <repo> <base> <bump function>
complete_pr() {
    local repo="$1" base="$2" bump="$3" dir sha state
    find_pr "$repo"
    if [[ $PR_STATE == MERGED ]]; then
        notice "$repo#$PR_NUMBER is merged already."
        return 0
    fi
    [[ $PR_BASE == "$base" ]] || fail "$repo#$PR_NUMBER is based on '$PR_BASE', not on '$base'"

    dir="$WORK/$(basename "$repo")"
    rm -rf "$dir"
    git clone --quiet --branch "$PR_HEAD" "https://github.com/$repo.git" "$dir"
    git_identity "$dir"
    (cd "$dir" && "$bump")
    if [[ -n $(git -C "$dir" status --porcelain) ]]; then
        git -C "$dir" commit --quiet -am "Bump version to $VERSION"
        git -C "$dir" push --quiet origin "HEAD:$PR_HEAD"
        echo "Version bump pushed to $repo#$PR_NUMBER."
    else
        echo "$repo#$PR_NUMBER is bumped already."
    fi
    sha="$(git -C "$dir" rev-parse HEAD)"

    wait_checks "$repo" "$PR_NUMBER"
    gh pr merge "$PR_NUMBER" --repo "$repo" --rebase --match-head-commit "$sha" \
        || fail "cannot merge $repo#$PR_NUMBER (review required, branch protection, conflict?): merge it by hand, then run this step again"
    for _ in $(seq 1 20); do
        state="$(gh pr view "$PR_NUMBER" --repo "$repo" --json state --jq .state)"
        [[ $state == MERGED ]] && break
        sleep 15
    done
    [[ $state == MERGED ]] || fail "$repo#$PR_NUMBER is still not merged"
    echo "$repo#$PR_NUMBER merged."
    echo "- $repo#$PR_NUMBER merged" >>"${GITHUB_STEP_SUMMARY:-/dev/null}"
}

# Replace a line, and make sure the file now holds the expected one.
# set_line <file> <sed expression> <expected line>
set_line() {
    local file="$1" expression="$2" expected="$3"
    [[ -f $file ]] || fail "$file not found in $(pwd)"
    sed -i -e "$expression" "$file"
    grep -qxF -- "$expected" "$file" || fail "could not set '$expected' in $file"
}

bump_doc() {
    set_line source/conf.py "s/^version = .*/version = '$MAJOR.$MINOR'/" "version = '$MAJOR.$MINOR'"
    set_line source/conf.py "s/^release = .*/release = '$VERSION'/" "release = '$VERSION'"
    set_line source/globals.rst "s/^\.\. |stable_version| replace:: .*/.. |stable_version| replace:: $VERSION/" \
        ".. |stable_version| replace:: $VERSION"
}

bump_site() {
    local url="https://galette.eu/download/$ARCHIVE_NAME"
    set_line hugo.toml "s|^\( *\)galette_last_release = .*|\1galette_last_release = '$VERSION'|" \
        "$(sed -n "s/^\( *\)galette_last_release = .*/\1/p" hugo.toml)galette_last_release = '$VERSION'"
    set_line hugo.toml "s|^\( *\)galette_stable_url = .*|\1galette_stable_url = '$url'|" \
        "$(sed -n "s/^\( *\)galette_stable_url = .*/\1/p" hugo.toml)galette_stable_url = '$url'"
}

step_draft() {
    [[ -f ${ARCHIVE:-} ]] || fail "no archive to attach (ARCHIVE)"
    [[ -f ${NOTES:-} ]] || fail "no release notes (NOTES)"
    local draft
    if draft="$(gh release view "$VERSION" --json isDraft --jq .isDraft 2>/dev/null)"; then
        [[ $draft == true ]] || fail "release $VERSION is published already: it is not rebuilt"
        gh release upload "$VERSION" "$ARCHIVE" --clobber
        gh release edit "$VERSION" --notes-file "$NOTES"
        echo "Draft release $VERSION refreshed."
    else
        gh release create "$VERSION" --draft --verify-tag --title "$VERSION" \
            --notes-file "$NOTES" "$ARCHIVE"
        echo "Draft release $VERSION created."
    fi
}

step_doc() {
    complete_pr "$DOC_REPO" "$MAINT" bump_doc

    # git galette publish: master, the published documentation, is
    # fast-forwarded to the maintenance branch. A plain push refuses anything
    # else.
    local dir="$WORK/doc-publish"
    rm -rf "$dir"
    git clone --quiet --no-checkout "https://github.com/$DOC_REPO.git" "$dir"
    if git -C "$dir" merge-base --is-ancestor "origin/$MAINT" origin/master; then
        echo "master of $DOC_REPO holds $MAINT already."
    else
        git -C "$dir" merge-base --is-ancestor origin/master "origin/$MAINT" \
            || fail "master of $DOC_REPO cannot be fast-forwarded to $MAINT: run 'git galette publish' there"
        git -C "$dir" push --quiet origin "origin/$MAINT:refs/heads/master" \
            || fail "cannot push master of $DOC_REPO: run 'git galette publish' there, then run this step again"
        echo "master of $DOC_REPO fast-forwarded to $MAINT."
    fi

    local anchor="v${MAJOR}${MINOR}${PATCH}0"
    wait_for "$DOC_URL" 30 "id=\"$anchor\"" \
        || fail "$DOC_URL has no $anchor after 30 minutes: check the documentation build, then run this step again"
}

step_release() {
    local json url
    json="$(gh release view "$VERSION" --json isDraft,assets)" \
        || fail "no release $VERSION: run the workflow again from the build step"
    jq -e --arg n "$ARCHIVE_NAME" '.assets | any(.name == $n)' <<<"$json" >/dev/null \
        || fail "release $VERSION has no $ARCHIVE_NAME: run the workflow again from the build step"
    if [[ $(jq -r .isDraft <<<"$json") == true ]]; then
        gh release edit "$VERSION" --draft=false
        echo "Release $VERSION published."
    else
        notice "Release $VERSION is published already."
    fi
    url="https://github.com/$GITHUB_REPOSITORY/releases/download/$VERSION/$ARCHIVE_NAME"
    wait_for "$url" 10 || fail "$url cannot be downloaded"
    echo "- release [$VERSION](https://github.com/$GITHUB_REPOSITORY/releases/tag/$VERSION) published" \
        >>"${GITHUB_STEP_SUMMARY:-/dev/null}"
}

# The draft advisories whose every patched version is exactly the one released.
# Those in triage are not drafts, they are never read. Published ones neither:
# running again only finds what is left.
#
# The logs are public and a draft is not: only numbers are printed. The errors
# of gh hold the URL, thus the identifier of the advisory: nothing but their
# HTTP status is shown.
#
# A high or critical one needs a CVE, or a request for it: GitHub may take
# weeks to answer, and does not tell that a request is pending. A maintainer
# says so in a comment of the advisory, "CVE requested".
ADVISORIES_ERRORS="$WORK/advisories-errors"

advisories_status() {
    grep -oE 'HTTP [0-9]{3}' "$ADVISORIES_ERRORS" | head -n1 || true
}

cve_requested() {
    local comments status
    if ! comments="$(gh api --paginate "repos/$GH_REPO/security-advisories/$1/comments?per_page=100" 2>"$ADVISORIES_ERRORS")"; then
        status="$(advisories_status)"
        echo "::warning::the comments of a security advisory cannot be read (${status:-no answer})"
        return 1
    fi
    jq -es 'add // [] | any(
        (.author_association | IN("OWNER", "MEMBER", "COLLABORATOR"))
        and ((.body // "") | test("^\\s*CVE requested\\.?\\s*$"; "i"))
    )' <<<"$comments" >/dev/null 2>&1
}

step_advisories() {
    local drafts selected ready=() left id state answer status published=0 failed=0
    local page="https://github.com/$GH_REPO/security/advisories?state=draft"

    [[ -n ${GH_TOKEN:-} ]] || fail "no token to publish the security advisories, see the step above"
    wait_for "https://github.com/$GITHUB_REPOSITORY/releases/download/$VERSION/$ARCHIVE_NAME" 1 \
        || fail "$ARCHIVE_NAME is not online: the advisories are published after the release"

    if ! drafts="$(gh api --paginate "repos/$GH_REPO/security-advisories?state=draft&per_page=100" 2>"$ADVISORIES_ERRORS")"; then
        status="$(advisories_status)"
        fail "cannot read the security advisories (${status:-no answer}): does the app have the 'Repository security advisories' permission?"
    fi

    # One line each: the identifier, then ready, cve (a CVE is needed) or
    # incomplete (no description, or no score).
    selected="$(jq -rs --arg v "$VERSION" '
        def trimmed: (. // "") | gsub("^\\s+|\\s+$"; "");
        add // [] | .[]
        | select(.state == "draft")
        | select((.vulnerabilities // []) | length > 0 and all(.patched_versions | trimmed == $v))
        | [
            .ghsa_id,
            (if (.description | trimmed) == ""
                or ([.cvss_severities.cvss_v3.score, .cvss_severities.cvss_v4.score] | all((. // 0) <= 0))
             then "incomplete"
             elif (.severity | IN("high", "critical")) and (.cve_id | trimmed) == "" then "cve"
             else "ready" end)
          ]
        | join(" ")' <<<"$drafts" 2>/dev/null)" || fail "cannot understand the list of security advisories"
    left=0
    while read -r id state; do
        [[ -n $id ]] || continue
        if [[ $state == ready ]] || { [[ $state == cve ]] && cve_requested "$id"; }; then
            ready+=("$id")
        else
            left=$((left + 1))
        fi
    done <<<"$selected"

    if [[ ${ADVISORIES_DRY_RUN:-false} == true ]]; then
        notice "dry run: ${#ready[@]} security advisories to publish, $left incomplete; none published"
        return 0
    fi

    for id in ${ready[@]+"${ready[@]}"}; do
        if answer="$(gh api --method PATCH "repos/$GH_REPO/security-advisories/$id" \
            -f state=published --jq .state 2>"$ADVISORIES_ERRORS")" && [[ $answer == published ]]; then
            published=$((published + 1))
        else
            failed=$((failed + 1))
            status="$(advisories_status)"
            echo "::warning::a security advisory could not be published (${status:-unexpected answer})"
        fi
    done

    echo "$published security advisories published, $left incomplete, $failed failed."
    echo "- security advisories: $published published, $left incomplete, $failed failed" \
        >>"${GITHUB_STEP_SUMMARY:-/dev/null}"
    if ((left + failed > 0)); then
        fail "$((left + failed)) security advisories are still drafts: complete them on $page, then run this step again. 'git galette advisories $VERSION' tells what is missing"
    fi
}

step_site() {
    # The website links the archive through galette.eu/download, which
    # redirects to the release: its link checker fails until it answers.
    local download="https://galette.eu/download/$ARCHIVE_NAME" post
    [[ $REHEARSAL == true ]] || curl -fsIL --max-time 60 "$download" >/dev/null \
        || fail "$download does not answer: the release must be published, and galette.eu must redirect to it"

    complete_pr "$WEBSITE_REPO" "$(gh api "repos/$WEBSITE_REPO" --jq .default_branch)" bump_site

    post="$(git show "$VERSION:.github/announce/$VERSION.en.txt" 2>/dev/null \
        | grep -oE 'https://galette\.eu/site/post/[0-9]{4}/[0-9]{2}/[0-9]{2}/[A-Za-z0-9_-]+/?' \
        | head -n1 || true)"
    if [[ -z $post ]]; then
        echo "::warning::the English announcement links no post: the announcement does not wait for the website"
        return 0
    fi
    wait_for "$post" 30 || fail "$post is not online after 30 minutes: check the website deployment, then run this step again"
}

step_docker() {
    gh api --method POST "repos/$DOCKER_REPO/dispatches" \
        -f event_type=galette-release -f "client_payload[version]=$VERSION" --silent \
        || fail "cannot ask $DOCKER_REPO for its release (is the release bot installed there?)"
    echo "$DOCKER_REPO asked to release Galette $VERSION, see its galette-release workflow."
    echo "- $DOCKER_REPO asked for its release" >>"${GITHUB_STEP_SUMMARY:-/dev/null}"
}

# Roadmap (organisation project): the Done cards of the version go to
# Released, and the Version field gets an option for the next patch release.
step_roadmap() {
    local project fields project_id status_id version_id done_id released_id option_id next
    project="$(gh api graphql -f query='
        query($owner: String!, $number: Int!) {
          organization(login: $owner) {
            projectV2(number: $number) {
              id
              fields(first: 50) {
                nodes {
                  ... on ProjectV2SingleSelectField { id name options { id name color description } }
                }
              }
            }
          }
        }' -f owner="$OWNER" -F number="$PROJECT_NUMBER")" || fail "cannot read the roadmap project"
    project_id="$(jq -r .data.organization.projectV2.id <<<"$project")"
    fields="$(jq -c '.data.organization.projectV2.fields.nodes' <<<"$project")"
    status_id="$(jq -r '.[] | select(.name == "Status") | .id' <<<"$fields")"
    version_id="$(jq -r '.[] | select(.name == "Version") | .id' <<<"$fields")"
    done_id="$(jq -r '.[] | select(.name == "Status") | .options[] | select(.name == "Done") | .id' <<<"$fields")"
    released_id="$(jq -r '.[] | select(.name == "Status") | .options[] | select(.name == "Released") | .id' <<<"$fields")"
    option_id="$(jq -r --arg v "$VERSION" '.[] | select(.name == "Version") | .options[] | select(.name == $v) | .id' <<<"$fields")"
    [[ -n $status_id && -n $version_id && -n $done_id && -n $released_id ]] \
        || fail "the roadmap has no Status (Done, Released) or Version field"

    if [[ -z $option_id ]]; then
        echo "::warning::the roadmap has no $VERSION version: no card to move"
    else
        local cursor='' page items moved=0 item
        while :; do
            page="$(gh api graphql -f query='
                query($id: ID!, $cursor: String) {
                  node(id: $id) {
                    ... on ProjectV2 {
                      items(first: 100, after: $cursor) {
                        pageInfo { hasNextPage endCursor }
                        nodes {
                          id
                          status: fieldValueByName(name: "Status") { ... on ProjectV2ItemFieldSingleSelectValue { optionId } }
                          version: fieldValueByName(name: "Version") { ... on ProjectV2ItemFieldSingleSelectValue { optionId } }
                        }
                      }
                    }
                  }
                }' -f id="$project_id" ${cursor:+-f cursor="$cursor"})" || fail "cannot read the roadmap cards"
            items="$(jq -r --arg d "$done_id" --arg v "$option_id" \
                '.data.node.items.nodes[] | select(.status.optionId == $d and .version.optionId == $v) | .id' <<<"$page")"
            for item in $items; do
                gh api graphql -f query='
                    mutation($project: ID!, $item: ID!, $field: ID!, $option: String!) {
                      updateProjectV2ItemFieldValue(input: {projectId: $project, itemId: $item, fieldId: $field, value: {singleSelectOptionId: $option}}) {
                        projectV2Item { id }
                      }
                    }' -f project="$project_id" -f item="$item" -f field="$status_id" -f option="$released_id" \
                    --silent || fail "cannot move card $item to Released"
                moved=$((moved + 1))
            done
            [[ $(jq -r .data.node.items.pageInfo.hasNextPage <<<"$page") == true ]] || break
            cursor="$(jq -r .data.node.items.pageInfo.endCursor <<<"$page")"
        done
        echo "$moved card(s) of $VERSION moved to Released."
        echo "- roadmap: $moved card(s) of $VERSION moved to Released" >>"${GITHUB_STEP_SUMMARY:-/dev/null}"
    fi

    # The options are given back with their ids, or the cards would lose
    # their version; the new one goes right after the released one.
    next="$MAJOR.$MINOR.$((PATCH + 1))"
    if jq -e --arg n "$next" '.[] | select(.name == "Version") | .options | any(.name == $n)' <<<"$fields" >/dev/null; then
        echo "The roadmap has a $next version already."
    else
        local options
        options="$(jq -c --arg v "$VERSION" --arg n "$next" '
            [.[] | select(.name == "Version") | .options[]] as $o
            | ($o | map(.name) | index($v)) as $i
            | ($o | map({id, name, color, description})) as $all
            | if $i == null then $all + [{name: $n, color: "GRAY", description: ""}]
              else $all[0:$i + 1] + [{name: $n, color: $all[$i].color, description: ""}] + $all[$i + 1:]
              end' <<<"$fields")"
        jq -n --arg id "$version_id" --argjson options "$options" \
            '{query: "mutation($id: ID!, $options: [ProjectV2SingleSelectFieldOptionInput!]!) { updateProjectV2Field(input: {fieldId: $id, singleSelectOptions: $options}) { projectV2Field { ... on ProjectV2SingleSelectField { id } } } }", variables: {id: $id, options: $options}}' \
            | gh api graphql --input - --silent || fail "cannot add the $next version to the roadmap"
        echo "Version $next added to the roadmap."
    fi
    notice "Hide the $VERSION column of the Roadmap view by hand: the API does not reach the views."
}

case "${1:-}" in
    draft | doc | release | advisories | site | docker | roadmap) "step_$1" ;;
    *) fail "usage: $0 draft|doc|release|advisories|site|docker|roadmap" ;;
esac
