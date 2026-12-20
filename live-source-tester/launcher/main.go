package main

import (
	"archive/zip"
	"bytes"
	_ "embed"
	"fmt"
	"io"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"syscall"
	"unsafe"
)

//go:embed payload.zip
var payload []byte

const version = "1.0.3"

func fail(msg string) {
	// 无控制台窗口时，用系统消息框报错
	user32 := syscall.NewLazyDLL("user32.dll")
	messageBox := user32.NewProc("MessageBoxW")
	title, _ := syscall.UTF16PtrFromString("直播源画质检测")
	text, _ := syscall.UTF16PtrFromString(msg)
	messageBox.Call(0, uintptr(unsafe.Pointer(text)), uintptr(unsafe.Pointer(title)), 0x10)
	os.Exit(1)
}

func extractTo(dir string) error {
	r, err := zip.NewReader(bytes.NewReader(payload), int64(len(payload)))
	if err != nil {
		return err
	}
	for _, f := range r.File {
		target := filepath.Join(dir, f.Name)
		if !strings.HasPrefix(target, filepath.Clean(dir)+string(os.PathSeparator)) {
			continue
		}
		if f.FileInfo().IsDir() {
			os.MkdirAll(target, 0o755)
			continue
		}
		if err := os.MkdirAll(filepath.Dir(target), 0o755); err != nil {
			return err
		}
		rc, err := f.Open()
		if err != nil {
			return err
		}
		out, err := os.OpenFile(target, os.O_CREATE|os.O_WRONLY|os.O_TRUNC, 0o644)
		if err != nil {
			rc.Close()
			return err
		}
		_, err = io.Copy(out, rc)
		out.Close()
		rc.Close()
		if err != nil {
			return err
		}
	}
	return nil
}

func main() {
	base, err := os.UserCacheDir()
	if err != nil {
		base = os.TempDir()
	}
	dir := filepath.Join(base, "LiveSourceTester", version)
	marker := filepath.Join(dir, ".ready")
	if _, err := os.Stat(marker); err != nil {
		tmp := dir + ".tmp"
		os.RemoveAll(tmp)
		if err := os.MkdirAll(tmp, 0o755); err != nil {
			fail("创建运行目录失败：" + err.Error())
		}
		if err := extractTo(tmp); err != nil {
			fail("解包运行文件失败：" + err.Error())
		}
		os.WriteFile(filepath.Join(tmp, ".ready"), []byte(version), 0o644)
		os.RemoveAll(dir)
		if err := os.Rename(tmp, dir); err != nil {
			// 并发启动时另一个进程可能已完成，直接用现有目录
			if _, serr := os.Stat(marker); serr != nil {
				fail("准备运行文件失败：" + err.Error())
			}
			os.RemoveAll(tmp)
		}
	}
	pythonw := filepath.Join(dir, "pythonw.exe")
	app := filepath.Join(dir, "app.py")
	args := append([]string{app}, os.Args[1:]...)
	cmd := exec.Command(pythonw, args...)
	cmd.Dir = dir
	cmd.SysProcAttr = &syscall.SysProcAttr{HideWindow: true}
	if err := cmd.Start(); err != nil {
		fail(fmt.Sprintf("启动失败：%v", err))
	}
	// 等待子进程结束，exe 进程与程序同生命周期
	cmd.Wait()
}
