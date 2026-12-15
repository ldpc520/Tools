@echo off
chcp 65001 >nul
rem ===== 改这里：留言系统地址（公网或家里 NAS 都行）=====
set "URL=http://你的留言系统地址/"
rem ===== 机号 = IP 最后一段 - OFFSET，如 192.168.0.174 -> 74 号机，OFFSET 填 100 =====
set "OFFSET=100"
rem ===== 只认这个网段的 IP，按网吧实际网段改 =====
set "NET=192.168.0."

powershell -NoProfile -ExecutionPolicy Bypass -Command ^
  "$ip = (Get-NetIPAddress -AddressFamily IPv4 | Where-Object { $_.IPAddress -like '%NET%*' } | Select-Object -First 1).IPAddress;" ^
  "if ($ip) { $pc = [int]($ip.Split('.')[3]) - %OFFSET% } else { $pc = '' };" ^
  "if ($pc -gt 0) { Start-Process ('%URL%?pc=' + $pc) } else { Start-Process '%URL%' }"
