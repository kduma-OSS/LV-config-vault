#!/bin/sh
# Runs a command in the current terminal and records the terminal settings around it, measured from outside the command:
# OUT.before and OUT.after (`stty -g`), OUT.code (the command's exit code). Usage: sh around.sh OUT COMMAND [ARG...]
out=$1
shift
# Ctrl+C in a test reaches the whole foreground group, this shell included: dash would exit with 130 once the command returns,
# even when the command handled the signal. A handler (not "ignore", which the command would inherit) keeps the script going.
trap : INT
# BSD/macOS sets the transient PENDIN bit (lflag 0x20000000, "retype pending input") whenever the terminal goes back to line mode;
# it clears on the next read and is no setting. Linux prints another format without "lflag=" and is passed through.
settings() {
    s=$(stty -g)
    case $s in
        *lflag=*)
            l=${s#*lflag=}
            l=${l%%:*}
            m=$(printf '%x' $((0x$l & ~0x20000000)))
            s=$(printf '%s' "$s" | sed "s/lflag=$l/lflag=$m/")
            ;;
    esac
    printf '%s\n' "$s"
}
settings > "$out.before"
"$@"
echo $? > "$out.code"
settings > "$out.after"
