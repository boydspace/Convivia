#!/usr/bin/env bash
# Runs only after the PHP test matrix passes, on a main-branch checkout.
set -euo pipefail

version=$(sed -nE 's/^ \* Version: ([0-9]+\.[0-9]+\.[0-9]+)$/\1/p' convivia.php)
[[ "$version" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || { echo "::error::Invalid plugin header version"; exit 1; }
grep -Fx "const VERSION = '$version';" convivia.php
tag="v$version"
repo="$GITHUB_REPOSITORY"
digest="sha256:$(sha256sum convivia.zip | cut -d' ' -f1)"
size=$(stat -c '%s' convivia.zip)

# Never republish an existing stable version or promote an older version to latest.
releases=$(gh release list --repo "$repo" --limit 100 --json tagName,isDraft,isPrerelease)
newest=$(jq -r '.[] | select(.isDraft == false and .isPrerelease == false) | .tagName | select(test("^v[0-9]+\\.[0-9]+\\.[0-9]+$"))' <<<"$releases" | sort -V | tail -n1)
if [[ -n "$newest" && "$(printf '%s\n%s\n' "$newest" "$tag" | sort -V | tail -n1)" == "$newest" ]]; then
    if [[ "$newest" == "$tag" ]]; then
        stable=$(gh api "repos/$repo/releases/tags/$tag")
        jq -e --arg tag "$tag" '.tag_name == $tag and (.draft|not) and (.prerelease|not) and any(.assets[]; .name=="convivia.zip" and .state=="uploaded" and (.digest|type=="string") and (.digest|test("^sha256:[a-f0-9]{64}$")))' <<<"$stable" >/dev/null
        echo "$tag is already published. Bump the plugin version for the next update; the released asset is immutable."
    else
        echo "Skipping older version $tag; $newest is already published."
    fi
    exit 0
fi

# If a tag exists, it must point to exactly the tested commit (including annotated tags).
set +e
refs=$(git ls-remote --exit-code origin "refs/tags/$tag" "refs/tags/$tag^{}")
rc=$?
set -e
if [[ "$rc" == 0 ]]; then
    pinned=$(awk '/\^\{\}$/ {print $1}' <<<"$refs")
    [[ -n "$pinned" ]] || pinned=$(awk 'NR==1 {print $1}' <<<"$refs")
    [[ "$pinned" == "$GITHUB_SHA" ]] || { echo "::error::Existing $tag does not point to the tested commit"; exit 1; }
elif [[ "$rc" != 2 ]]; then
    echo "::error::Could not verify remote tag"; exit 1
fi

if jq -e --arg tag "$tag" 'any(.[]; .tagName==$tag)' <<<"$releases" >/dev/null; then
    info=$(gh release view "$tag" --repo "$repo" --json databaseId,isDraft,isPrerelease,targetCommitish)
    jq -e --arg sha "$GITHUB_SHA" '(.isDraft == true) and (.isPrerelease == false) and (.targetCommitish == $sha)' <<<"$info" >/dev/null
    # Only retry the upload to a draft pinned to this exact commit.
else
    gh release create "$tag" --repo "$repo" --target "$GITHUB_SHA" --title "Convivia $tag" --draft --generate-notes
    info=$(gh release view "$tag" --repo "$repo" --json databaseId,isDraft,isPrerelease,targetCommitish)
    jq -e --arg sha "$GITHUB_SHA" '(.isDraft == true) and (.isPrerelease == false) and (.targetCommitish == $sha)' <<<"$info" >/dev/null
fi
release_id=$(jq -er '.databaseId' <<<"$info")
gh release upload "$tag" convivia.zip --repo "$repo" --clobber

# Wait for GitHub to report the uploaded archive's SHA-256 digest before publishing.
verify_asset() {
    jq -e --arg hash "$digest" --argjson size "$size" '
      [.assets[] | select(.name=="convivia.zip")] as $a |
      ($a|length)==1 and $a[0].state=="uploaded" and $a[0].size==$size and $a[0].digest==$hash
    ' >/dev/null
}
verified=0
for attempt in 1 2 3 4 5 6; do
    metadata=$(gh api "repos/$repo/releases/$release_id")
    if verify_asset <<<"$metadata"; then verified=1; break; fi
    sleep 3
done
[[ "$verified" == 1 ]] || { echo "::error::GitHub asset checksum unavailable or incorrect; release remains a draft."; exit 1; }

gh release edit "$tag" --repo "$repo" --draft=false --latest
published=$(gh api "repos/$repo/releases/latest")
jq -e --arg tag "$tag" '.tag_name==$tag and (.draft|not) and (.prerelease|not)' <<<"$published" >/dev/null
verify_asset <<<"$published"
[[ "$(gh api "repos/$repo/commits/$tag" --jq .sha)" == "$GITHUB_SHA" ]]
echo "Published $tag from $GITHUB_SHA with verified $digest"
echo "Install: https://github.com/$repo/releases/download/$tag/convivia.zip"
