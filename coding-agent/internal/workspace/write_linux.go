//go:build linux

package workspace

import (
	"bytes"
	"crypto/rand"
	"encoding/hex"
	"errors"
	"fmt"
	"io/fs"
	"os"
	"path"

	"golang.org/x/sys/unix"
)

// Replace applies one approved file change after checking the original content.
// Callers must serialize approvals and writes.
func (w *Workspace) Replace(name string, before, after []byte, existed, remove bool) error {
	name, err := w.Validate(name)
	if err != nil {
		return err
	}
	if len(after) > MaxFile || (!remove && !SafeText(after)) {
		return errors.New("replacement is binary, sensitive, or too large")
	}
	parent, err := w.open(path.Dir(name), unix.O_RDONLY|unix.O_DIRECTORY)
	if err != nil {
		return fmt.Errorf("cannot open parent: %w", err)
	}
	defer parent.Close()
	base := path.Base(name)
	current, readErr := w.Read(name)
	if existed {
		if readErr != nil || !bytes.Equal(current, before) {
			return errors.New("file changed since preview")
		}
	} else if readErr == nil || !errors.Is(readErr, fs.ErrNotExist) {
		return errors.New("new file is no longer absent or could not be checked")
	}
	if remove {
		if !existed {
			return errors.New("cannot delete missing file")
		}
		return unix.Unlinkat(int(parent.Fd()), base, 0)
	}
	if !existed {
		fd, err := unix.Openat(int(parent.Fd()), base, unix.O_WRONLY|unix.O_CREAT|unix.O_EXCL|unix.O_NOFOLLOW|unix.O_CLOEXEC, 0644)
		if err != nil {
			return err
		}
		f := os.NewFile(uintptr(fd), name)
		n, err := f.Write(after)
		if err == nil && n != len(after) {
			err = errors.New("incomplete write")
		}
		if closeErr := f.Close(); err == nil {
			err = closeErr
		}
		if err != nil {
			return fmt.Errorf("create failed; partial file may remain: %w", err)
		}
		return nil
	}
	var st unix.Stat_t
	if err := unix.Fstatat(int(parent.Fd()), base, &st, unix.AT_SYMLINK_NOFOLLOW); err != nil || st.Mode&unix.S_IFMT != unix.S_IFREG || st.Nlink != 1 {
		return errors.New("target is no longer a regular single-link file")
	}
	var random [16]byte
	if _, err := rand.Read(random[:]); err != nil {
		return err
	}
	temp := ".agent-" + hex.EncodeToString(random[:])
	fd, err := unix.Openat(int(parent.Fd()), temp, unix.O_WRONLY|unix.O_CREAT|unix.O_EXCL|unix.O_NOFOLLOW|unix.O_CLOEXEC, st.Mode&0777)
	if err != nil {
		return err
	}
	defer unix.Unlinkat(int(parent.Fd()), temp, 0)
	f := os.NewFile(uintptr(fd), temp)
	n, err := f.Write(after)
	if err == nil && n != len(after) {
		err = errors.New("incomplete write")
	}
	if closeErr := f.Close(); err == nil {
		err = closeErr
	}
	if err != nil {
		return err
	}
	current, err = w.Read(name)
	if err != nil || !bytes.Equal(current, before) {
		return errors.New("file changed since preview")
	}
	return unix.Renameat(int(parent.Fd()), temp, int(parent.Fd()), base)
}
