#!/bin/sh
# Runs a command in the current terminal and records the terminal settings around it, measured from outside the command:
# OUT.before and OUT.after (`stty -g`), OUT.code (the command's exit code). Usage: sh around.sh OUT COMMAND [ARG...]
out=$1
shift
stty -g > "$out.before"
"$@"
echo $? > "$out.code"
stty -g > "$out.after"
