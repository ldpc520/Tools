# exe 打包说明

`直播源画质检测.exe` 是单个 Windows 程序，双击运行，不用装 Python。

## 原理

Go 启动器（`launcher/main.go`）把 Python 3.12 嵌入式运行时和
`live_source_tester.py`（打包时改名 `app.py`）压缩后嵌进 exe，
图标和 manifest 通过 rsrc 嵌为 PE 资源。首次运行解包到
`%LOCALAPPDATA%\LiveSourceTester\<版本>`，然后用内置 pythonw
启动程序，浏览器自动打开界面。

## 重新打包步骤

1. 下载 Python 嵌入式运行时：
   https://www.python.org/ftp/python/3.12.8/python-3.12.8-embed-amd64.zip
   解压后放入 `live_source_tester.py` 并改名为 `app.py`，
   整体压成 `launcher/payload.zip`。
2. 生成图标资源：
   `rsrc -ico icon.ico -manifest launcher/app.manifest -o launcher/rsrc.syso`
   （rsrc: github.com/akavel/rsrc）
3. 交叉编译（Linux/macOS/Windows 均可）：
   `GOOS=windows GOARCH=amd64 go build -ldflags "-H=windowsgui -s -w" -o 直播源画质检测.exe ./launcher`
