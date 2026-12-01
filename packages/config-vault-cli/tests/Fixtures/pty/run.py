"""Runs a command in a new pseudo-terminal that is its controlling terminal (driver for tests/Tui/Pty.php).

Usage: python3 -I run.py COLUMNS ROWS COMMAND [ARG...]

pty.fork() makes the child a session leader with the pty slave as its controlling terminal (setsid + TIOCSCTTY, via forkpty and
login_tty), so the command and its grandchildren can open /dev/tty. The window size is set by the child before exec, so the command
never sees the 0x0 of a fresh pty.

Everything the command writes to the terminal is copied to our stdout as it arrives. Our stdin carries line commands:
    send HEX            write the bytes (hex encoded) to the terminal, as if typed
    resize COLS ROWS    change the window size (the kernel sends SIGWINCH to the foreground process group)
The exit code is the command's, or 128 + the signal that killed it. Works with Linux and macOS (no util-linux or BSD script).
"""

import errno
import fcntl
import os
import pty
import select
import struct
import sys
import termios


def winsize(fd, columns, rows):
    fcntl.ioctl(fd, termios.TIOCSWINSZ, struct.pack("HHHH", rows, columns, 0, 0))


def write_all(fd, data):
    while data:
        data = data[os.write(fd, data):]


def main():
    columns, rows, command = int(sys.argv[1]), int(sys.argv[2]), sys.argv[3:]
    pid, master = pty.fork()

    if pid == 0:
        try:
            winsize(0, columns, rows)
            os.execvp(command[0], command)
        finally:
            os._exit(127)

    control = sys.stdin.fileno()
    pending = b""
    status = None
    open_inputs = [master, control]

    while master in open_inputs:
        timeout = 0.05 if status is not None else 0.5
        ready, _, _ = select.select(open_inputs, [], [], timeout)

        if master in ready:
            try:
                data = os.read(master, 65536)
            except OSError as e:
                if e.errno != errno.EIO:
                    raise
                data = b""
            if data:
                write_all(1, data)
            else:
                open_inputs.remove(master)

        if control in ready:
            chunk = os.read(control, 65536)
            if not chunk:
                open_inputs.remove(control)
            pending += chunk
            while b"\n" in pending:
                line, pending = pending.split(b"\n", 1)
                parts = line.decode().split()
                if parts[:1] == ["send"] and len(parts) == 2:
                    write_all(master, bytes.fromhex(parts[1]))
                elif parts[:1] == ["resize"] and len(parts) == 3:
                    winsize(master, int(parts[1]), int(parts[2]))

        if status is None:
            done, status_now = os.waitpid(pid, os.WNOHANG)
            if done:
                status = status_now
        elif not ready:
            # the command exited and the terminal stayed quiet (a grandchild may hold it open): stop
            break

    if status is None:
        _, status = os.waitpid(pid, 0)

    sys.exit(os.WEXITSTATUS(status) if os.WIFEXITED(status) else 128 + os.WTERMSIG(status))


main()
