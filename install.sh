#!/bin/sh
# Installs Stand, Bia on Telegram, then sets it up:
#
#   curl -fsSL https://raw.githubusercontent.com/crabphp/stand/main/install.sh | sh
#
# Both are one file each, PHP inside: Bia (the agent, when it is missing or
# too old for Stand) and Stand, in STAND_INSTALL_DIR (default
# ~/.local/bin). Then `stand setup` asks for the AI model, the bot's token
# and your Telegram account, and starts it as a service.
set -eu

# The first Bia whose `bia --stdio` asks its questions of Stand.
BIA_NEEDED=0.1.13

main() {
    dir="${STAND_INSTALL_DIR:-$HOME/.local/bin}"
    case "$(uname -s)" in
        Linux) os=linux ;;
        Darwin) os=macos ;;
        *) fail "Stand runs on Linux and macOS; on Windows, run this in WSL." ;;
    esac
    case "$(uname -m)" in
        x86_64 | amd64) arch=x86_64 ;;
        aarch64 | arm64) arch=aarch64 ;;
        *) fail "no build for $(uname -m)." ;;
    esac
    command -v curl > /dev/null || fail "curl is needed."
    tmp="$(mktemp -d)"
    trap 'rm -rf "$tmp"' EXIT
    mkdir -p "$dir"
    export PATH="$dir:$PATH"

    have="$(bia --version 2> /dev/null || true)"
    if [ -n "$have" ] && newer_or_same "$have" "$BIA_NEEDED"; then
        echo "Bia $have is installed."
    else
        fetch crabphp/bia bia
    fi
    fetch crabphp/stand stand

    case ":$ORIGINAL_PATH:" in
        *":$dir:"*) ;;
        *)
            echo
            echo "$dir is not on your PATH. Add this to your shell's startup file:"
            echo "  export PATH=\"$dir:\$PATH\""
            ;;
    esac
    echo
    # Its questions are answered here, even with this script piped into sh;
    # with no terminal to ask on (a script, ssh without -t), they wait.
    if (exec < /dev/tty) 2> /dev/null; then
        "$dir/stand" setup < /dev/tty
    else
        echo "Next: stand setup"
    fi
}

# Downloads a project's latest release for this system, checks it, and puts it in place.
fetch() {
    repo="https://github.com/$1/releases/latest/download"
    file="$2-$os-$arch.tar.gz"
    echo "Downloading $file..."
    # GitHub's downloads fail now and then (a 504): try again before giving up.
    curl -fsSL --retry 3 --retry-delay 2 -o "$tmp/$file" "$repo/$file" || fail "could not download $repo/$file"
    curl -fsSL --retry 3 --retry-delay 2 -o "$tmp/$2.sums" "$repo/SHA256SUMS" || fail "could not download $repo/SHA256SUMS"
    want="$(awk -v f="$file" '$2 == f { print $1 }' "$tmp/$2.sums")"
    if command -v sha256sum > /dev/null; then
        got="$(sha256sum "$tmp/$file" | awk '{ print $1 }')"
    else
        got="$(shasum -a 256 "$tmp/$file" | awk '{ print $1 }')"
    fi
    [ -n "$want" ] && [ "$want" = "$got" ] || fail "checksum mismatch for $file."
    tar xzf "$tmp/$file" -C "$tmp"
    mv "$tmp/$2" "$dir/$2"
    chmod +x "$dir/$2"
    echo "Installed $2 $("$dir/$2" --version) to $dir/$2"
}

# Whether version $1 is $2 or later.
newer_or_same() {
    [ "$(printf '%s\n%s\n' "$2" "$1" | sort -V | head -n 1)" = "$2" ]
}

fail() {
    echo "install.sh: $*" >&2
    exit 1
}

ORIGINAL_PATH="$PATH"
main "$@"
