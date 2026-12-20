@echo off
chcp 65001 >nul
title 创建桌面快捷方式
cd /d "%~dp0"
powershell -NoProfile -ExecutionPolicy Bypass -Command "$ws=New-Object -ComObject WScript.Shell; $desk=[Environment]::GetFolderPath('Desktop'); $lnk=$ws.CreateShortcut((Join-Path $desk '直播源画质检测.lnk')); $lnk.TargetPath=(Join-Path '%~dp0' 'start.bat'); $lnk.WorkingDirectory='%~dp0'; $lnk.IconLocation=(Join-Path '%~dp0' 'icon.ico'); $lnk.Description='直播源画质批量检测'; $lnk.Save()"
if %errorlevel%==0 (
    echo 已在桌面创建「直播源画质检测」快捷方式，双击即可启动。
) else (
    echo 创建失败，请右键 start.bat 手动发送到桌面快捷方式，再在属性里换图标为 icon.ico。
)
pause
