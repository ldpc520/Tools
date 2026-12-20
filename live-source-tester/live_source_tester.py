#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""
直播源画质批量检测工具 v1.0.3
零依赖：只使用 Python 标准库（Python 3.8+），无需 pip 安装任何包。

用法：
  1) 图形界面（推荐）：直接运行本文件，自动打开浏览器
       python live_source_tester.py
  2) 命令行：
       python live_source_tester.py 列表.m3u --min-height 1080 -o 高清源.txt
       python live_source_tester.py 列表.txt --exact 1920x1080 --format m3u

检测原理：
  - HLS(m3u8)：读主清单的 RESOLUTION；没有标注时抓一小段分片，
    解析 H.264/H.265 的 SPS 得到真实分辨率。
  - DASH(mpd)：读 Representation 的 width/height。
  - FLV / TS / MP4 直链：抓开头一小段，解析 SPS 或容器头。
  - RTMP/RTSP 零依赖无法探测，会标记为不支持。
"""

import argparse
import concurrent.futures
import gzip
import io
import json
import re
import sys
import threading
import time
import urllib.error
import urllib.parse
import urllib.request
import uuid
import webbrowser
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

VERSION = "1.0.3"
UA = ("Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 "
      "(KHTML, like Gecko) Chrome/124.0 Safari/537.36")
MAX_SOURCES = 5000

# ---------------------------------------------------------------- 数据结构

class Source:
    __slots__ = ("name", "url", "group", "logo")

    def __init__(self, name, url, group="", logo=""):
        self.name = name or "未命名"
        self.url = url.strip()
        self.group = group or ""
        self.logo = logo or ""

    def to_dict(self):
        return {"name": self.name, "url": self.url,
                "group": self.group, "logo": self.logo}


URL_RE = re.compile(r"(?:https?|rtmps?|rtsp|udp|rtp)://[^\s\"'<>]+", re.I)


def parse_playlist(text):
    """解析 M3U / TXT(名称,地址) / 纯地址列表，返回 Source 列表。"""
    sources = []
    if not text:
        return sources
    text = text.replace("\r\n", "\n").replace("\r", "\n")
    pending_name = ""
    pending_group = ""
    pending_logo = ""
    cur_group = ""
    for raw in text.split("\n"):
        line = raw.strip().lstrip("﻿")
        if not line:
            continue
        if line.startswith("#EXTINF"):
            pending_name = line.rsplit(",", 1)[-1].strip() if "," in line else ""
            m = re.search(r'group-title="([^"]*)"', line)
            pending_group = m.group(1) if m else ""
            m = re.search(r'tvg-logo="([^"]*)"', line)
            pending_logo = m.group(1) if m else ""
            if not pending_name:
                m = re.search(r'tvg-name="([^"]*)"', line)
                pending_name = m.group(1) if m else ""
            continue
        if line.startswith("#"):
            continue
        # TXT 分组行：分类名,#genre#
        if "#genre#" in line:
            cur_group = line.split(",", 1)[0].strip()
            continue
        m = URL_RE.search(line)
        if not m:
            continue
        url = m.group(0).rstrip(",;")
        name = pending_name
        group = pending_group or cur_group
        if not name:
            before = line[:m.start()].strip().rstrip(",， \t")
            # 形如 名称,http://... 或 名称 http://...
            name = before.split(",")[-1].strip() if before else ""
        if not name:
            name = urllib.parse.urlparse(url).hostname or "未命名"
        sources.append(Source(name, url, group, pending_logo))
        pending_name = pending_group = pending_logo = ""
    return sources


# 央视频道标准名称：统一成 CCTV1-综合 这种格式
CCTV_CHANNELS = {
    1: "综合", 2: "财经", 3: "综艺", 4: "中文国际", 5: "体育",
    6: "电影", 7: "国防军事", 8: "电视剧", 9: "纪录", 10: "科教",
    11: "戏曲", 12: "社会与法", 13: "新闻", 14: "少儿", 15: "音乐",
    16: "奥林匹克", 17: "农业农村",
}
_CN_NUM = {"一": 1, "二": 2, "三": 3, "四": 4, "五": 5, "六": 6, "七": 7,
           "八": 8, "九": 9, "十": 10, "十一": 11, "十二": 12, "十三": 13,
           "十四": 14, "十五": 15, "十六": 16, "十七": 17}
# 只有名称没有编号时的关键词映射（长词优先）
_CCTV_KEYWORDS = [
    ("体育赛事", "CCTV5+-体育赛事"), ("中文国际", "CCTV4-中文国际"),
    ("国防军事", "CCTV7-国防军事"), ("农业农村", "CCTV17-农业农村"),
    ("奥林匹克", "CCTV16-奥林匹克"), ("社会与法", "CCTV12-社会与法"),
    ("综合", "CCTV1-综合"), ("财经", "CCTV2-财经"),
    ("综艺", "CCTV3-综艺"), ("体育", "CCTV5-体育"),
    ("电影", "CCTV6-电影"), ("电视剧", "CCTV8-电视剧"),
    ("纪录", "CCTV9-纪录"), ("科教", "CCTV10-科教"),
    ("戏曲", "CCTV11-戏曲"), ("新闻", "CCTV13-新闻"),
    ("少儿", "CCTV14-少儿"), ("音乐", "CCTV15-音乐"),
    ("军事", "CCTV7-国防军事"), ("农业", "CCTV17-农业农村"),
]


def standardize_cctv_name(name):
    """把各种写法的央视频道名统一成 CCTV1-综合 格式；非央视原样返回。"""
    if not name:
        return name
    raw = name.strip()
    # CCTV-4K / CCTV8K 超高清频道（要在去后缀之前判断）
    m = re.match(r"(?i)^CCTV[\s\-_]?([48])K(?![0-9])", raw)
    if m:
        return "CCTV%sK-超高清" % m.group(1)
    # 去掉常见画质/版本后缀再判断
    core = re.sub(r"(?i)[\s\-_·]*(高清|超高清|标清|HD|FHD|UHD|4K|8K|"
                  r"频道|台)\s*$", "", raw).strip()
    # CCTV + 编号（5+ 单独处理）
    m = re.search(r"(?i)CCTV[\s\-_]?(\d{1,2})(\s*\+|PLUS)?", core)
    if m:
        num = int(m.group(1))
        if num == 5 and m.group(2):
            return "CCTV5+-体育赛事"
        if num in CCTV_CHANNELS:
            out = "CCTV%d-%s" % (num, CCTV_CHANNELS[num])
            if num == 4:      # 中文国际分亚洲/欧洲/美洲版，保留区分
                for region in ("亚洲", "欧洲", "美洲"):
                    if region in core:
                        out += "（%s）" % region
                        break
            return out
        return raw            # 编号不存在的频道不动
    # 央视 + 中文/阿拉伯数字 + 套
    m = re.search(r"央视\s*(十七|十六|十五|十四|十三|十二|十一|十|"
                  r"[一二三四五六七八九]|\d{1,2})\s*套?", core)
    if m:
        token = m.group(1)
        num = int(token) if token.isdigit() else _CN_NUM.get(token, 0)
        if num in CCTV_CHANNELS:
            return "CCTV%d-%s" % (num, CCTV_CHANNELS[num])
    # 央视 + 频道名（如 央视新闻、央视少儿）
    if "央视" in core or "中央电视台" in core:
        for kw, std in _CCTV_KEYWORDS:
            if kw in core:
                return std
    return raw


def split_probe_url(url):
    """处理直播源常见后缀：地址$备注、地址|Referer=..&User-Agent=.."""
    headers = {}
    probe = url
    if "|" in probe:
        probe, _, extra = probe.partition("|")
        for pair in extra.split("&"):
            if "=" in pair:
                k, v = pair.split("=", 1)
                headers[k.strip()] = urllib.parse.unquote(v.strip())
    if "$" in probe:
        probe = probe.split("$", 1)[0]
    return probe.strip(), headers


# ---------------------------------------------------------------- 网络抓取

def fetch(url, timeout=8, max_bytes=512 * 1024, extra_headers=None,
          range_bytes=None):
    """抓取 URL 前 max_bytes 字节。返回 dict，失败时带 error。"""
    headers = {"User-Agent": UA, "Accept": "*/*",
               "Accept-Encoding": "gzip"}
    if extra_headers:
        headers.update(extra_headers)
    if range_bytes:
        headers["Range"] = "bytes=%d-%d" % range_bytes
    req = urllib.request.Request(url, headers=headers)
    t0 = time.time()
    try:
        with urllib.request.urlopen(req, timeout=timeout) as resp:
            data = resp.read(max_bytes + 1)
            total = None
            cr = resp.headers.get("Content-Range", "")
            m = re.search(r"/(\d+)\s*$", cr)
            if m:
                total = int(m.group(1))
            elif resp.headers.get("Content-Length", "").isdigit() \
                    and not range_bytes:
                total = int(resp.headers["Content-Length"])
            if resp.headers.get("Content-Encoding", "").lower() == "gzip" \
                    and data[:2] == b"\x1f\x8b":
                try:
                    data = gzip.decompress(data)
                except Exception:
                    pass
            return {"ok": True, "status": resp.status,
                    "final_url": resp.geturl(),
                    "content_type": resp.headers.get("Content-Type", ""),
                    "data": data[:max_bytes], "total": total,
                    "elapsed": time.time() - t0}
    except urllib.error.HTTPError as e:
        try:
            data = e.read(4096)
        except Exception:
            data = b""
        return {"ok": False, "status": e.code, "error": "HTTP %d" % e.code,
                "data": data, "final_url": url, "content_type": "",
                "total": None, "elapsed": time.time() - t0}
    except Exception as e:
        msg = str(e)
        if "timed out" in msg or "timeout" in msg.lower():
            msg = "连接超时"
        elif "Name or service not known" in msg or "getaddrinfo" in msg:
            msg = "域名解析失败"
        elif "Connection refused" in msg:
            msg = "连接被拒绝"
        elif "CERTIFICATE" in msg or "SSL" in msg:
            msg = "SSL 证书错误"
        return {"ok": False, "status": 0, "error": msg[:80], "data": b"",
                "final_url": url, "content_type": "", "total": None,
                "elapsed": time.time() - t0}


# ---------------------------------------------------------------- SPS 解析

class BitReader:
    def __init__(self, data):
        self.data = data
        self.pos = 0

    def bit(self):
        if self.pos // 8 >= len(self.data):
            raise ValueError("eof")
        b = (self.data[self.pos // 8] >> (7 - self.pos % 8)) & 1
        self.pos += 1
        return b

    def bits(self, n):
        v = 0
        for _ in range(n):
            v = (v << 1) | self.bit()
        return v

    def ue(self):
        zeros = 0
        while self.bit() == 0:
            zeros += 1
            if zeros > 31:
                raise ValueError("ue too long")
        return (1 << zeros) - 1 + (self.bits(zeros) if zeros else 0)

    def se(self):
        v = self.ue()
        return (v + 1) // 2 if v % 2 else -(v // 2)


def _rbsp(data):
    return data.replace(b"\x00\x00\x03", b"\x00\x00")


def _valid_dim(w, h):
    return 16 <= w <= 16384 and 16 <= h <= 16384 and 0.2 <= w / h <= 5


def parse_h264_sps(nal):
    """nal 含 1 字节 NAL 头。返回 (w,h) 或 None。"""
    try:
        r = BitReader(_rbsp(nal[1:]))
        profile = r.bits(8)
        r.bits(8)            # constraint flags
        r.bits(8)            # level
        r.ue()               # sps id
        chroma = 1
        if profile in (100, 110, 122, 244, 44, 83, 86, 118, 128, 138,
                       139, 134, 135):
            chroma = r.ue()
            if chroma == 3:
                r.bit()
            r.ue()           # bit_depth_luma-8
            r.ue()           # bit_depth_chroma-8
            r.bit()          # qpprime
            if r.bit():      # seq_scaling_matrix_present
                return None  # 极少见，放弃
        r.ue()               # log2_max_frame_num-4
        poc_type = r.ue()
        if poc_type == 0:
            r.ue()
        elif poc_type == 1:
            r.bit()
            r.se()
            r.se()
            for _ in range(r.ue()):
                r.se()
        r.ue()               # max_num_ref_frames
        r.bit()              # gaps
        w_mbs = r.ue() + 1
        h_map = r.ue() + 1
        frame_only = r.bit()
        if not frame_only:
            r.bit()          # mb_adaptive
        r.bit()              # direct_8x8
        crop = [0, 0, 0, 0]
        if r.bit():          # frame_cropping
            crop = [r.ue(), r.ue(), r.ue(), r.ue()]
        if chroma == 0:
            unit_x, unit_y = 1, 2 - frame_only
        elif chroma == 1:
            unit_x, unit_y = 2, 2 * (2 - frame_only)
        elif chroma == 2:
            unit_x, unit_y = 2, 1 * (2 - frame_only)
        else:
            unit_x, unit_y = 1, 2 - frame_only
        w = w_mbs * 16 - (crop[0] + crop[1]) * unit_x
        h = (2 - frame_only) * h_map * 16 - (crop[2] + crop[3]) * unit_y
        return (w, h) if _valid_dim(w, h) else None
    except Exception:
        return None


def _hevc_ptl(r, max_sub):
    r.bits(2); r.bit(); r.bits(5)          # profile space/tier/idc
    r.bits(32)                              # compatibility
    r.bits(4)                               # progressive/interlaced/...
    r.bits(44)                              # constraint indicators
    r.bits(8)                               # level
    sub_profile = []
    sub_level = []
    for _ in range(8):
        sub_profile.append(r.bit())
        sub_level.append(r.bit())
    for i in range(max_sub):
        if sub_profile[i]:
            r.bits(2); r.bit(); r.bits(5); r.bits(32); r.bits(4); r.bits(44)
        if sub_level[i]:
            r.bits(8)


def parse_hevc_sps(nal):
    """nal 含 2 字节 NAL 头。返回 (w,h) 或 None。"""
    try:
        r = BitReader(_rbsp(nal[2:]))
        r.bits(4)                # vps id
        max_sub = r.bits(3)
        r.bit()                  # temporal nesting
        _hevc_ptl(r, max_sub)
        r.ue()                   # sps id
        chroma = r.ue()
        if chroma == 3:
            r.bit()
        w = r.ue()
        h = r.ue()
        if r.bit():              # conformance window
            left, right = r.ue(), r.ue()
            top, bottom = r.ue(), r.ue()
            sub_w = 2 if chroma in (1, 2) else 1
            sub_h = 2 if chroma == 1 else 1
            w -= (left + right) * sub_w
            h -= (top + bottom) * sub_h
        return (w, h) if _valid_dim(w, h) else None
    except Exception:
        return None


def scan_annexb(data):
    """在 Annex B 码流里找 SPS。返回 (w,h,codec) 或 None。"""
    i = 0
    n = len(data)
    while i < n - 4:
        j = data.find(b"\x00\x00\x01", i)
        if j < 0:
            break
        start = j + 3
        # 下一个起始码决定 NAL 结束
        k = data.find(b"\x00\x00\x01", start)
        end = k if k > 0 else min(n, start + 4096)
        if end > start and data[end - 1] == 0:
            end -= 1
        nal = data[start:end]
        if len(nal) >= 4:
            t264 = nal[0] & 0x1F
            if t264 == 7 and not (nal[0] & 0x80):
                dim = parse_h264_sps(nal)
                if dim:
                    return dim[0], dim[1], "H.264"
            t265 = (nal[0] >> 1) & 0x3F
            if t265 == 33 and len(nal) >= 8:
                dim = parse_hevc_sps(nal)
                if dim:
                    return dim[0], dim[1], "H.265"
        i = start
    return None


def scan_avcc(data):
    """在 avcC 配置里找 SPS（长度前缀）。"""
    idx = data.find(b"avcC")
    if idx < 0 or idx + 11 >= len(data):
        return None
    p = idx + 4 + 5              # version/profile/compat/level/lengthSize
    if p >= len(data):
        return None
    num = data[p] & 0x1F
    p += 1
    for _ in range(max(num, 1)):
        if p + 2 > len(data):
            break
        ln = int.from_bytes(data[p:p + 2], "big")
        p += 2
        if 0 < ln <= len(data) - p:
            dim = parse_h264_sps(data[p:p + ln])
            if dim:
                return dim[0], dim[1], "H.264"
        p += ln
    return None


def parse_ts(data):
    """解复用 TS，按 PID 拼 PES 负载后扫 SPS。"""
    # 判断包长
    pkt = 188
    for cand in (188, 192, 204):
        if len(data) > cand * 3 and data[0] == 0x47 \
                and data[cand] == 0x47 and data[cand * 2] == 0x47:
            pkt = cand
            break
    if not data or data[0] != 0x47:
        # 找同步
        off = data.find(b"\x47", 0, 4096)
        if off < 0:
            return scan_annexb(data)
        data = data[off:]
    streams = {}
    for off in range(0, len(data) - 188 + 1, pkt):
        p = data[off:off + 188]
        if p[0] != 0x47:
            continue
        pusi = (p[1] >> 6) & 1
        pid = ((p[1] & 0x1F) << 8) | p[2]
        afc = (p[3] >> 4) & 3
        pos = 4
        if afc in (2, 3):
            pos += 1 + p[4]
        if afc == 2 or pos >= 188:
            continue
        payload = p[pos:]
        if pusi and payload[:3] == b"\x00\x00\x01" and len(payload) > 9:
            hdr_len = payload[8]
            payload = payload[9 + hdr_len:]
        streams.setdefault(pid, bytearray()).extend(payload)
    for buf in streams.values():
        if len(buf) > 64:
            dim = scan_annexb(bytes(buf))
            if dim:
                return dim
    return scan_annexb(data)


def parse_flv(data):
    if data[:3] != b"FLV":
        return scan_annexb(data)
    pos = 13
    while pos + 11 <= len(data):
        tag_type = data[pos]
        size = int.from_bytes(data[pos + 1:pos + 4], "big")
        body = data[pos + 11:pos + 11 + size]
        if tag_type == 9 and len(body) > 5:
            codec = body[0] & 0x0F
            if codec == 7 and body[1] == 0:      # AVC sequence header
                dim = scan_avcc(b"avcC" + body[5:])
                if dim:
                    return dim
            dim = scan_annexb(body)
            if dim:
                return dim
        if size <= 0:
            break
        pos += 11 + size + 4
    return scan_annexb(data)


def parse_mp4(data):
    for typ, codec in ((b"avc1", "H.264"), (b"hvc1", "H.265"),
                       (b"hev1", "H.265"), (b"av01", "AV1"),
                       (b"mp4v", "MPEG-4")):
        idx = data.find(typ)
        while idx >= 0:
            if idx + 32 <= len(data):
                w = int.from_bytes(data[idx + 28:idx + 30], "big")
                h = int.from_bytes(data[idx + 30:idx + 32], "big")
                if _valid_dim(w, h):
                    return w, h, codec
            idx = data.find(typ, idx + 1)
    dim = scan_avcc(data)
    if dim:
        return dim
    idx = data.find(b"tkhd")
    while idx >= 0:
        # tkhd 末尾 8 字节是宽高（16.16 定点），box 大小在 idx-4
        if idx >= 4:
            size = int.from_bytes(data[idx - 4:idx], "big")
            end = idx - 4 + size
            if 0 < size <= 200 and end <= len(data) and end - 8 >= idx:
                w = int.from_bytes(data[end - 8:end - 4], "big") >> 16
                h = int.from_bytes(data[end - 4:end], "big") >> 16
                if _valid_dim(w, h):
                    return w, h, ""
        idx = data.find(b"tkhd", idx + 1)
    return scan_annexb(data)


def parse_media_bytes(data):
    if not data:
        return None
    if data[:3] == b"FLV":
        return parse_flv(data)
    if data[4:8] in (b"ftyp", b"styp", b"moov", b"free", b"skip",
                     b"mdat", b"sidx", b"moof"):
        return parse_mp4(data)
    if data[0] == 0x47:
        return parse_ts(data)
    return scan_annexb(data) or parse_mp4(data)


# ---------------------------------------------------------------- 探测逻辑

def quality_label(w, h):
    if not w or not h:
        return "未知"
    short = min(w, h)
    if short >= 2000 or w >= 3800:
        return "4K"
    if short >= 1300:
        return "1440p"
    if short >= 1000:
        return "1080p"
    if short >= 700:
        return "720p"
    if short >= 540:
        return "576p"
    if short >= 460:
        return "480p"
    if short >= 340:
        return "360p"
    return "%dp" % short


def _parse_attrs(s):
    attrs = {}
    for m in re.finditer(r'([A-Z0-9-]+)=("[^"]*"|[^,]*)', s):
        attrs[m.group(1)] = m.group(2).strip('"')
    return attrs


def _codec_name(codecs):
    if not codecs:
        return ""
    c = codecs.lower()
    if "avc" in c:
        return "H.264"
    if "hev" in c or "hvc" in c:
        return "H.265"
    if "av01" in c:
        return "AV1"
    if "vp9" in c or "vp09" in c:
        return "VP9"
    return codecs.split(",")[0].strip()


def _parse_hls(text, base_url):
    variants, segments = [], []
    init_url, key_method, key_url = "", "", ""
    endlist = False
    pending_attrs, pending_dur = None, 0.0
    for raw in text.splitlines():
        ln = raw.strip()
        if ln.startswith("#EXT-X-STREAM-INF"):
            pending_attrs = _parse_attrs(
                ln.split(":", 1)[1] if ":" in ln else "")
        elif ln.startswith("#EXT-X-MAP"):
            m = re.search(r'URI="([^"]+)"', ln)
            if m:
                init_url = urllib.parse.urljoin(base_url, m.group(1))
        elif ln.startswith("#EXT-X-KEY"):
            attrs = _parse_attrs(ln.split(":", 1)[1] if ":" in ln else "")
            key_method = attrs.get("METHOD", "")
            if attrs.get("URI"):
                key_url = urllib.parse.urljoin(base_url, attrs["URI"])
        elif ln.startswith("#EXT-X-ENDLIST"):
            endlist = True
        elif ln.startswith("#EXTINF"):
            try:
                pending_dur = float(ln.split(":", 1)[1].split(",")[0])
            except Exception:
                pending_dur = 0.0
        elif ln and not ln.startswith("#"):
            url = urllib.parse.urljoin(base_url, ln)
            if pending_attrs is not None:
                variants.append((pending_attrs, url))
                pending_attrs = None
            else:
                segments.append((pending_dur, url))
                pending_dur = 0.0
    return {"variants": variants, "segments": segments, "init_url": init_url,
            "key_method": key_method, "key_url": key_url,
            "endlist": endlist}


def _verify_segments(parsed, timeout, headers, known_bitrate=0):
    """严格验证：抓最新分片 + 密钥 + 测速。
    返回 (playability, note, dim_or_None, bitrate)。"""
    problems = []
    # 加密密钥
    if parsed["key_method"] and parsed["key_method"] != "NONE":
        if parsed["key_method"] == "AES-128" and parsed["key_url"]:
            kr = fetch(parsed["key_url"], timeout, 1024, headers)
            if not kr["ok"] or len(kr["data"]) < 16:
                return ("不可播", "加密密钥拿不到", None, 0)
        else:
            problems.append("加密方式 %s 播放器未必支持"
                            % parsed["key_method"])
    segments = parsed["segments"]
    if not segments:
        return ("不可播", "清单里没有分片", None, 0)
    data = b""
    if parsed["init_url"]:
        r = fetch(parsed["init_url"], timeout, 512 * 1024, headers)
        if r["ok"]:
            data += r["data"]
        else:
            problems.append("初始化分片失败")
    targets = segments[-3:]          # 最新 3 个分片（直播边缘）
    ok_count, dim, bitrate = 0, None, known_bitrate
    slow = False
    for dur, seg_url in targets:
        r = fetch(seg_url, timeout, 1024 * 1024, headers,
                  range_bytes=(0, 1024 * 1024 - 1))
        if not r["ok"] or not r["data"]:
            problems.append("分片%s" % (r.get("error") or "为空"))
            continue
        ok_count += 1
        if dim is None:
            dim = parse_media_bytes(data + r["data"])
        total = r["total"]
        if total and dur > 0:
            need = total * 8 / dur            # 需要的码率 bps
            if not bitrate:
                bitrate = int(need)
            got = len(r["data"]) * 8 / max(r["elapsed"], 0.01)
            # 只抓了前 1MB 测速，留足余量：速度不到需求 8 成判卡顿风险
            if got < need * 0.8:
                slow = True
    if ok_count == 0:
        return ("不可播", "最新分片抓不到（%s）" % (problems[0] if problems
                else "未知"), dim, bitrate)
    if ok_count < len(targets):
        problems.append("%d/%d 个分片失败" % (len(targets) - ok_count,
                                              len(targets)))
    if slow:
        problems.append("下载速度跟不上码率，可能卡顿")
    if dim is None and not parsed["init_url"]:
        problems.append("分片里没解析到画面参数")
    if problems:
        return ("存疑", "；".join(problems), dim, bitrate)
    return ("可播放", "最新 %d 个分片正常" % ok_count, dim, bitrate)


def probe_hls(text, base_url, timeout, headers, deep, depth=0, strict=False):
    """返回 dict(width,height,bitrate,codec,note,playability,play_note)。"""
    parsed = _parse_hls(text, base_url)
    variants, segments = parsed["variants"], parsed["segments"]
    if variants:
        def score(v):
            attrs = v[0]
            w = h = 0
            m = re.match(r"(\d+)x(\d+)", attrs.get("RESOLUTION", ""))
            if m:
                w, h = int(m.group(1)), int(m.group(2))
            bw = int(attrs.get("BANDWIDTH", 0) or 0)
            return (w * h, bw)
        attrs, vurl = max(variants, key=score)
        w = h = 0
        m = re.match(r"(\d+)x(\d+)", attrs.get("RESOLUTION", ""))
        if m:
            w, h = int(m.group(1)), int(m.group(2))
        bw = int(attrs.get("BANDWIDTH", 0) or 0)
        codec = _codec_name(attrs.get("CODECS", ""))
        note = "主清单 %d 档" % len(variants) if len(variants) > 1 else ""
        playability, play_note = "", ""
        if ((not w or not bw) and deep or strict) and depth < 2:
            sub = fetch(vurl, timeout, 256 * 1024, headers)
            if not sub["ok"]:
                if strict:
                    playability = "不可播"
                    play_note = "子清单打不开（%s）" % sub.get("error", "")
            else:
                inner = probe_hls(sub["data"].decode("utf-8", "ignore"),
                                  sub["final_url"], timeout, headers,
                                  deep, depth + 1, strict)
                if inner:
                    w = w or inner["width"]
                    h = h or inner["height"]
                    bw = bw or inner["bitrate"]
                    codec = codec or inner["codec"]
                    playability = inner.get("playability", "")
                    play_note = inner.get("play_note", "")
        return {"width": w, "height": h, "bitrate": bw, "codec": codec,
                "note": note, "playability": playability,
                "play_note": play_note}
    if segments and (deep or strict):
        if strict:
            playability, play_note, dim, bitrate = _verify_segments(
                parsed, timeout, headers)
            if dim:
                return {"width": dim[0], "height": dim[1],
                        "bitrate": bitrate, "codec": dim[2],
                        "note": "分片解析", "playability": playability,
                        "play_note": play_note}
            return {"width": 0, "height": 0, "bitrate": bitrate,
                    "codec": "", "note": "分片未解析出分辨率",
                    "playability": playability, "play_note": play_note}
        dur, seg_url = segments[0]
        data = b""
        if parsed["init_url"]:
            r = fetch(parsed["init_url"], timeout, 512 * 1024, headers)
            if r["ok"]:
                data += r["data"]
        r = fetch(seg_url, timeout, 1024 * 1024, headers,
                  range_bytes=(0, 1024 * 1024 - 1))
        bitrate = 0
        if r["ok"]:
            data += r["data"]
            if r["total"] and dur > 0:
                bitrate = int(r["total"] * 8 / dur)
        dim = parse_media_bytes(data)
        if dim:
            return {"width": dim[0], "height": dim[1], "bitrate": bitrate,
                    "codec": dim[2], "note": "分片解析",
                    "playability": "", "play_note": ""}
        return {"width": 0, "height": 0, "bitrate": bitrate, "codec": "",
                "note": "分片未解析出分辨率", "playability": "",
                "play_note": ""}
    return {"width": 0, "height": 0, "bitrate": 0, "codec": "",
            "note": "清单无分辨率标注" if not deep else "无可用分片",
            "playability": "不可播" if strict else "",
            "play_note": "清单里没有分片" if strict else ""}


def probe_dash(text, base_url="", timeout=8, headers=None, strict=False):
    best = None
    for m in re.finditer(r"<Representation\b([^>]*)>", text):
        attrs = dict(re.findall(r'(\w+)="([^"]*)"', m.group(1)))
        w = int(attrs.get("width", 0) or 0)
        h = int(attrs.get("height", 0) or 0)
        bw = int(attrs.get("bandwidth", 0) or 0)
        if w and h and (best is None or w * h > best[0] * best[1]):
            best = (w, h, bw, _codec_name(attrs.get("codecs", "")),
                    attrs.get("id", ""))
    if not best:
        m = re.search(
            r'<AdaptationSet\b[^>]*\bwidth="(\d+)"[^>]*\bheight="(\d+)"', text)
        if m:
            best = (int(m.group(1)), int(m.group(2)), 0, "", "")
    if not best:
        return {"width": 0, "height": 0, "bitrate": 0, "codec": "",
                "note": "MPD 无分辨率标注",
                "playability": "存疑" if strict else "",
                "play_note": "MPD 无分辨率标注" if strict else ""}
    playability, play_note = "", ""
    if strict:
        playability, play_note = _verify_dash(text, base_url, timeout,
                                              headers or {}, best)
    return {"width": best[0], "height": best[1], "bitrate": best[2],
            "codec": best[3], "note": "MPD 清单",
            "playability": playability, "play_note": play_note}


def _verify_dash(text, base_url, timeout, headers, best):
    """按 SegmentTemplate 拼初始化/媒体分片地址验证。"""
    m = re.search(r"<SegmentTemplate\b([^>]*)>", text)
    if not m:
        # SegmentList / SegmentBase 等形式暂不深验
        return ("存疑", "DASH 分片形式未深验")
    attrs = dict(re.findall(r'(\w+)="([^"]*)"', m.group(1)))
    base = base_url
    bm = re.search(r"<BaseURL>([^<]+)</BaseURL>", text)
    if bm:
        base = urllib.parse.urljoin(base_url, bm.group(1).strip())
    start = int(attrs.get("startNumber", 1) or 1)

    def fill(tpl):
        tpl = tpl.replace("$RepresentationID$", best[4] or "")
        tpl = tpl.replace("$Bandwidth$", str(best[2]))
        tpl = re.sub(r"\$Number(?:%0(\d+)d)?\$",
                     lambda mm: str(start).zfill(int(mm.group(1) or 0)),
                     tpl)
        tpl = tpl.replace("$$", "$")
        return tpl

    for key in ("initialization", "media"):
        tpl = attrs.get(key, "")
        if not tpl or "$Time$" in tpl:
            continue
        url = urllib.parse.urljoin(base, fill(tpl))
        r = fetch(url, timeout, 256 * 1024, headers,
                  range_bytes=(0, 256 * 1024 - 1))
        if not r["ok"] or not r["data"]:
            return ("不可播", "DASH %s 分片抓不到（%s）"
                    % (key, r.get("error", "为空")))
    return ("可播放", "DASH 分片正常")


def verify_direct_stream(url, timeout, headers):
    """直链严格验证：持续读几秒，看数据是否稳定流出。"""
    req_headers = {"User-Agent": UA, "Accept": "*/*"}
    if headers:
        req_headers.update(headers)
    req = urllib.request.Request(url, headers=req_headers)
    t0 = time.time()
    got, data = 0, b""
    try:
        with urllib.request.urlopen(req, timeout=timeout) as resp:
            while time.time() - t0 < 2.5 and got < 3 * 1024 * 1024:
                chunk = resp.read(64 * 1024)
                if not chunk:
                    break
                got += len(chunk)
                if len(data) < 1024 * 1024:
                    data += chunk
    except Exception as e:
        return ("不可播", "持续读取失败：%s" % str(e)[:50], None)
    elapsed = max(time.time() - t0, 0.01)
    dim = parse_media_bytes(data)
    if got < 32 * 1024:
        return ("存疑", "只读到 %dKB 就断了" % (got // 1024), dim)
    if dim is None:
        return ("存疑", "有数据流出但没解析到画面参数", None)
    speed = got * 8 / elapsed / 1000
    return ("可播放", "数据流正常（约 %.0f kbps）" % speed, dim)


def probe_source(src, timeout=8, deep=True, strict=False):
    t0 = time.time()
    result = {"name": src.name, "url": src.url, "group": src.group,
              "logo": src.logo, "ok": False, "width": 0, "height": 0,
              "quality": "未知", "bitrate": 0, "codec": "",
              "latency_ms": 0, "status": "", "note": "",
              "playability": "", "play_note": ""}
    probe_url, headers = split_probe_url(src.url)
    scheme = urllib.parse.urlparse(probe_url).scheme.lower()
    if scheme not in ("http", "https"):
        result["status"] = "不支持"
        result["note"] = "%s 协议零依赖无法探测" % scheme.upper()
        return result
    r = fetch(probe_url, timeout, 512 * 1024, headers)
    result["latency_ms"] = int(r["elapsed"] * 1000)
    if not r["ok"]:
        result["status"] = "失败"
        result["note"] = r.get("error", "请求失败")
        return result
    data = r["data"]
    text_head = data[:4096].decode("utf-8", "ignore")
    info = None
    try:
        if "#EXTM3U" in text_head or "#EXT-X-" in text_head:
            info = probe_hls(data.decode("utf-8", "ignore"),
                             r["final_url"], timeout, headers, deep,
                             strict=strict)
        elif "<MPD" in text_head:
            info = probe_dash(data.decode("utf-8", "ignore"),
                              r["final_url"], timeout, headers, strict)
        else:
            dim = parse_media_bytes(data)
            if not dim and r["total"] and r["total"] > len(data) and deep:
                # MP4 的 moov 可能在文件尾部，补抓尾部
                tail = fetch(probe_url, timeout, 1024 * 1024, headers,
                             range_bytes=(max(0, r["total"] - 1024 * 1024),
                                          r["total"] - 1))
                if tail["ok"]:
                    dim = parse_media_bytes(tail["data"])
            if dim:
                info = {"width": dim[0], "height": dim[1], "bitrate": 0,
                        "codec": dim[2], "note": "直链解析"}
            elif deep and len(data) >= 512 * 1024:
                more = fetch(probe_url, timeout, 2 * 1024 * 1024, headers,
                             range_bytes=(0, 2 * 1024 * 1024 - 1))
                if more["ok"]:
                    dim = parse_media_bytes(more["data"])
                    if dim:
                        info = {"width": dim[0], "height": dim[1],
                                "bitrate": 0, "codec": dim[2],
                                "note": "直链解析"}
            if strict:
                playability, play_note, vdim = verify_direct_stream(
                    probe_url, timeout, headers)
                if info is None:
                    info = {"width": 0, "height": 0, "bitrate": 0,
                            "codec": "", "note": "直链解析"}
                if vdim and not info["width"]:
                    info["width"], info["height"] = vdim[0], vdim[1]
                    info["codec"] = info["codec"] or vdim[2]
                info["playability"] = playability
                info["play_note"] = play_note
    except Exception as e:
        result["status"] = "失败"
        result["note"] = "解析异常: %s" % str(e)[:60]
        return result
    result["ok"] = True
    result["status"] = "正常"
    if info:
        result["width"] = info["width"]
        result["height"] = info["height"]
        result["bitrate"] = info["bitrate"]
        result["codec"] = info["codec"]
        result["note"] = info["note"]
        result["playability"] = info.get("playability", "")
        result["play_note"] = info.get("play_note", "")
    else:
        result["note"] = "连通但未解析出分辨率"
    result["quality"] = quality_label(result["width"], result["height"])
    result["latency_ms"] = int((time.time() - t0) * 1000)
    return result


def run_batch(sources, workers=20, timeout=8, deep=True, strict=False,
              progress=None, cancel=None):
    results = [None] * len(sources)
    done = 0
    lock = threading.Lock()
    with concurrent.futures.ThreadPoolExecutor(max_workers=workers) as ex:
        futs = {ex.submit(probe_source, s, timeout, deep, strict): i
                for i, s in enumerate(sources)}
        for fut in concurrent.futures.as_completed(futs):
            if cancel is not None and cancel.is_set():
                for f in futs:
                    f.cancel()
                break
            i = futs[fut]
            try:
                results[i] = fut.result()
            except Exception as e:
                s = sources[i]
                results[i] = {"name": s.name, "url": s.url, "group": s.group,
                              "logo": s.logo, "ok": False, "width": 0,
                              "height": 0, "quality": "未知", "bitrate": 0,
                              "codec": "", "latency_ms": 0, "status": "失败",
                              "note": str(e)[:60]}
            with lock:
                done += 1
                if progress:
                    progress(done, len(sources), results[i])
    return [r for r in results if r is not None]


# ---------------------------------------------------------------- 导出

def export_text(results, fmt="txt"):
    if fmt == "urls":
        return "\n".join(r["url"] for r in results) + "\n"
    if fmt == "m3u":
        out = ["#EXTM3U"]
        for r in results:
            attrs = ""
            if r.get("logo"):
                attrs += ' tvg-logo="%s"' % r["logo"]
            if r.get("group"):
                attrs += ' group-title="%s"' % r["group"]
            out.append("#EXTINF:-1%s,%s" % (attrs, r["name"]))
            out.append(r["url"])
        return "\n".join(out) + "\n"
    if fmt == "csv":
        def esc(v):
            v = str(v)
            return '"%s"' % v.replace('"', '""') if any(
                c in v for c in ',"\n') else v
        rows = ["名称,分组,分辨率,画质,码率(kbps),编码,状态,播放验证,验证说明,耗时(ms),地址,备注"]
        for r in results:
            res = "%dx%d" % (r["width"], r["height"]) if r["width"] else ""
            rows.append(",".join(esc(x) for x in [
                r["name"], r["group"], res, r["quality"],
                r["bitrate"] // 1000 if r["bitrate"] else "",
                r["codec"], r["status"], r.get("playability", ""),
                r.get("play_note", ""), r["latency_ms"], r["url"],
                r["note"]]))
        return "﻿" + "\n".join(rows) + "\n"
    # txt：按分组输出 名称,地址
    out = []
    last_group = None
    for r in results:
        if r.get("group") and r["group"] != last_group:
            out.append("%s,#genre#" % r["group"])
            last_group = r["group"]
        out.append("%s,%s" % (r["name"], r["url"]))
    return "\n".join(out) + "\n"


def filter_results(results, min_height=0, exact=""):
    out = []
    ew = eh = 0
    m = re.match(r"(\d+)\s*[xX×]\s*(\d+)", exact or "")
    if m:
        ew, eh = int(m.group(1)), int(m.group(2))
    for r in results:
        if ew and (r["width"], r["height"]) != (ew, eh):
            continue
        if min_height and min(r["width"], r["height"]) < min_height \
                and r["height"] < min_height:
            continue
        out.append(r)
    return out



# ---------------------------------------------------------------- Web 界面

ICON_B64 = (
    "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")

HTML_PAGE = r"""<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>直播源画质批量检测</title>
<link rel="icon" type="image/png" href="data:image/png;base64,__ICON__">
<style>
  * { box-sizing: border-box; }
  body { margin:0; font-family:"Microsoft YaHei","PingFang SC",sans-serif;
         background:#f4f6f5; color:#222; font-size:14px; }
  header { background:#1c2b21; color:#fff; padding:12px 20px;
           display:flex; align-items:center; gap:12px; flex-wrap:wrap; }
  header img.logo { width:38px; height:38px; border-radius:9px; }
  header h1 { font-size:19px; margin:0; font-weight:600; }
  header span { color:#b9d8c2; font-size:12px; }
  main { max-width:1280px; margin:16px auto; padding:0 14px 40px; }
  .card { background:#fff; border:1px solid #e2e8e4; border-radius:8px;
          padding:14px 16px; margin-bottom:14px; }
  .card h2 { font-size:15px; margin:0 0 10px; color:#166b2c; }
  textarea { width:100%; min-height:130px; border:1px solid #ccd6cf;
             border-radius:6px; padding:9px; font-family:Consolas,monospace;
             font-size:12.5px; resize:vertical; }
  textarea.dragover { border-color:#20a53a; background:#f0faf2; }
  .row { display:flex; gap:10px; flex-wrap:wrap; align-items:center;
         margin-top:10px; }
  .row label { color:#555; font-size:13px; }
  input[type=number], input[type=text], select {
    height:30px; border:1px solid #ccd6cf; border-radius:6px;
    padding:0 8px; font-size:13px; background:#fff; }
  input[type=number] { width:64px; }
  button { height:30px; padding:0 14px; border:1px solid #20a53a;
           background:#fff; color:#20a53a; border-radius:6px;
           font-size:13px; cursor:pointer; white-space:nowrap; }
  button:hover:not(:disabled) { background:#20a53a; color:#fff; }
  button:disabled { opacity:.45; cursor:not-allowed; }
  button.primary { background:#20a53a; color:#fff; }
  button.primary:hover:not(:disabled) { background:#178a30; }
  button.danger { border-color:#d9534f; color:#d9534f; }
  button.danger:hover:not(:disabled) { background:#d9534f; color:#fff; }
  .progress-wrap { display:none; margin-top:12px; }
  .progress-bar { height:10px; background:#e6efe8; border-radius:5px;
                  overflow:hidden; }
  .progress-fill { height:100%; width:0; background:#20a53a;
                   transition:width .25s; }
  .progress-text { font-size:12.5px; color:#555; margin-top:5px; }
  .stats { display:flex; gap:10px; flex-wrap:wrap; }
  .stat { background:#f0faf2; border:1px solid #d3ecd9; border-radius:8px;
          padding:8px 16px; text-align:center; min-width:92px; }
  .stat b { display:block; font-size:19px; color:#166b2c; }
  .stat span { font-size:12px; color:#666; }
  .table-wrap { overflow-x:auto; }
  table { width:100%; border-collapse:collapse; min-width:860px; }
  th, td { padding:7px 8px; border-bottom:1px solid #edf1ee;
           text-align:left; font-size:13px; vertical-align:middle; }
  th { color:#166b2c; background:#f7fbf8; white-space:nowrap; }
  td.url { font-family:Consolas,monospace; font-size:11.5px; color:#555;
           max-width:340px; overflow:hidden; text-overflow:ellipsis;
           white-space:nowrap; }
  td.name { max-width:200px; overflow:hidden; text-overflow:ellipsis;
            white-space:nowrap; }
  .badge { display:inline-block; padding:1px 8px; border-radius:10px;
           font-size:12px; background:#e8f5ec; color:#166b2c;
           border:1px solid #bfe3ca; white-space:nowrap; }
  .badge.hd { background:#20a53a; color:#fff; border-color:#20a53a; }
  .badge.bad { background:#fdecec; color:#c0392b; border-color:#f3c6c3; }
  .badge.unknown { background:#f2f2f2; color:#777; border-color:#ddd; }
  .muted { color:#888; font-size:12px; }
  .toast { position:fixed; left:50%; bottom:28px; transform:translateX(-50%);
           background:#1c2b21; color:#fff; padding:9px 20px;
           border-radius:6px; font-size:13.5px; display:none; z-index:99;
           box-shadow:0 4px 16px rgba(0,0,0,.25); }
  @media (max-width:640px) {
    header h1 { font-size:16px; }
    .stat { min-width:70px; padding:6px 10px; }
    button { padding:0 10px; }
  }
</style>
</head>
<body>
<header>
  <img class="logo" src="data:image/png;base64,__ICON__" alt="">
  <h1>直播源画质批量检测</h1>
  <span>零依赖 · 只用 Python 标准库 · v__VERSION__</span>
</header>
<main>
  <section class="card">
    <h2>1. 导入直播源</h2>
    <textarea id="input" placeholder="把直播源列表粘贴到这里，支持：&#10;· M3U 格式（#EXTINF + 地址）&#10;· TXT 格式（名称,地址，可带 分组,#genre#）&#10;· 纯地址一行一个&#10;也可以把 .m3u / .txt 文件直接拖进来"></textarea>
    <div class="row">
      <button id="btnFile">选择文件导入</button>
      <input type="file" id="file" accept=".m3u,.m3u8,.txt" multiple hidden>
      <input type="text" id="subUrl" placeholder="或输入订阅地址 https://..." style="flex:1;min-width:200px">
      <button id="btnFetch">拉取订阅</button>
      <button id="btnSample">填入示例</button>
      <span class="muted" id="inputCount"></span>
    </div>
    <div class="row">
      <label>并发 <input type="number" id="workers" value="20" min="1" max="100"></label>
      <label>超时(秒) <input type="number" id="timeout" value="8" min="2" max="60"></label>
      <label><input type="checkbox" id="deep" checked> 深度探测（清单没标注时抓分片解析真实分辨率）</label>
      <label><input type="checkbox" id="dedupe" checked> 去掉重复地址</label>
      <label><input type="checkbox" id="strict" checked> 严格播放验证（抓最新分片+密钥+测速，更慢）</label>
      <label><input type="checkbox" id="cctvNames" checked> 央视名称标准化（CCTV1-综合）</label>
      <button class="primary" id="btnStart">开始检测</button>
      <button class="danger" id="btnCancel" disabled>停止</button>
    </div>
    <div class="progress-wrap" id="progressWrap">
      <div class="progress-bar"><div class="progress-fill" id="progressFill"></div></div>
      <div class="progress-text" id="progressText"></div>
    </div>
  </section>

  <section class="card" id="resultCard" style="display:none">
    <h2>2. 检测结果</h2>
    <div class="stats" id="stats"></div>
    <div class="row">
      <label>分辨率筛选
        <select id="filterRes">
          <option value="all">全部</option>
          <option value="ge2160">≥ 4K (2160p)</option>
          <option value="ge1440">≥ 1440p</option>
          <option value="ge1080">≥ 1080p</option>
          <option value="eq1080">= 1080p</option>
          <option value="ge720">≥ 720p</option>
          <option value="eq720">= 720p</option>
          <option value="lt720">&lt; 720p</option>
          <option value="unknown">分辨率未知</option>
          <option value="failed">检测失败</option>
        </select>
      </label>
      <label>播放验证
        <select id="filterPlay">
          <option value="all">全部</option>
          <option value="可播放">只看可播放</option>
          <option value="存疑">只看存疑</option>
          <option value="不可播">只看不可播</option>
        </select>
      </label>
      <label>精确 <input type="text" id="filterExact" placeholder="如 1920x1080" style="width:110px"></label>
      <label>搜索 <input type="text" id="filterText" placeholder="名称/分组" style="width:130px"></label>
      <label>排序
        <select id="sortBy">
          <option value="orig">原始顺序</option>
          <option value="res">分辨率高→低</option>
          <option value="latency">耗时低→高</option>
          <option value="name">名称</option>
        </select>
      </label>
      <span class="muted" id="filterCount"></span>
    </div>
    <div class="row">
      <button id="btnCctv">标准化央视名称</button>
      <button id="btnSelFiltered">全选当前筛选</button>
      <button id="btnSelNone">取消全选</button>
      <span class="muted" id="selCount"></span>
    </div>
    <div class="table-wrap">
      <table>
        <thead><tr>
          <th></th><th>名称</th><th>分组</th><th>分辨率</th><th>画质</th>
          <th>码率</th><th>编码</th><th>状态</th><th>播放验证</th><th>耗时</th><th>地址</th>
        </tr></thead>
        <tbody id="tbody"></tbody>
      </table>
    </div>
  </section>

  <section class="card" id="exportCard" style="display:none">
    <h2>3. 导出 / 复制</h2>
    <div class="row" style="margin-top:0">
      <label>范围
        <select id="exportScope">
          <option value="filtered">当前筛选结果</option>
          <option value="selected">已勾选的</option>
          <option value="all">全部结果</option>
        </select>
      </label>
      <label>格式
        <select id="exportFmt">
          <option value="txt">TXT（名称,地址）</option>
          <option value="m3u">M3U</option>
          <option value="urls">纯地址</option>
          <option value="csv">CSV 报表</option>
        </select>
      </label>
      <button class="primary" id="btnCopy">复制到剪贴板</button>
      <button id="btnDownload">导出文件</button>
      <span class="muted" id="exportCount"></span>
    </div>
  </section>
</main>
<div class="toast" id="toast"></div>
<script>
"use strict";
const $ = id => document.getElementById(id);
let results = [];          // 全部结果（带 _idx 原始顺序、_sel 勾选）
let jobId = null, pollTimer = null;

function toast(msg) {
  const t = $("toast"); t.textContent = msg; t.style.display = "block";
  clearTimeout(t._h); t._h = setTimeout(() => t.style.display = "none", 2600);
}
function esc(s) {
  return String(s ?? "").replace(/[&<>"']/g,
    c => ({"&":"&amp;","<":"&lt;",">":"&gt;",'"':"&quot;","'":"&#39;"}[c]));
}

/* ---------- 导入 ---------- */
$("btnFile").onclick = () => $("file").click();
$("file").onchange = async e => {
  let text = "";
  for (const f of e.target.files) text += await f.text() + "\n";
  if (text) { $("input").value = text; countInput(); toast("已导入 " + e.target.files.length + " 个文件"); }
};
const ta = $("input");
ta.addEventListener("dragover", e => { e.preventDefault(); ta.classList.add("dragover"); });
ta.addEventListener("dragleave", () => ta.classList.remove("dragover"));
ta.addEventListener("drop", async e => {
  e.preventDefault(); ta.classList.remove("dragover");
  let text = "";
  for (const f of e.dataTransfer.files) text += await f.text() + "\n";
  if (text) { ta.value = text; countInput(); }
});
ta.addEventListener("input", countInput);
function countInput() {
  const n = (ta.value.match(/https?:\/\/|rtmps?:\/\/|rtsp:\/\//g) || []).length;
  $("inputCount").textContent = n ? ("识别到约 " + n + " 个地址") : "";
}
$("btnFetch").onclick = async () => {
  const url = $("subUrl").value.trim();
  if (!url) return toast("先填订阅地址");
  toast("正在拉取订阅…");
  try {
    const r = await fetch("/api/fetch", {method:"POST",
      headers:{"Content-Type":"application/json"},
      body: JSON.stringify({url})});
    const d = await r.json();
    if (!d.ok) return toast("拉取失败：" + d.error);
    ta.value = d.text; countInput();
    toast("订阅拉取成功");
  } catch (e) { toast("拉取失败：" + e.message); }
};
$("btnSample").onclick = () => {
  ta.value = [
    "#EXTM3U",
    '#EXTINF:-1 group-title="测试",Apple 示例流(多档)',
    "https://devstreaming-cdn.apple.com/videos/streaming/examples/img_bipbop_adv_example_fmp4/master.m3u8",
    "央视一套,https://example.com/cctv1.m3u8",
    "某卫视,http://example.com/live.flv"
  ].join("\n");
  countInput();
};

/* ---------- 检测 ---------- */
$("btnStart").onclick = async () => {
  if (!ta.value.trim()) return toast("先粘贴或导入直播源列表");
  $("btnStart").disabled = true; $("btnCancel").disabled = false;
  $("progressWrap").style.display = "block";
  results = [];
  try {
    const r = await fetch("/api/test", {method:"POST",
      headers:{"Content-Type":"application/json"},
      body: JSON.stringify({
        text: ta.value,
        workers: +$("workers").value || 20,
        timeout: +$("timeout").value || 8,
        deep: $("deep").checked,
        strict: $("strict").checked,
        cctv_names: $("cctvNames").checked,
        dedupe: $("dedupe").checked
      })});
    const d = await r.json();
    if (!d.ok) throw new Error(d.error || "启动失败");
    jobId = d.job_id;
    pollTimer = setInterval(poll, 400); poll();
  } catch (e) {
    toast("启动失败：" + e.message);
    $("btnStart").disabled = false; $("btnCancel").disabled = true;
  }
};
$("btnCancel").onclick = async () => {
  if (jobId) await fetch("/api/cancel", {method:"POST",
    headers:{"Content-Type":"application/json"},
    body: JSON.stringify({job_id: jobId})});
};
async function poll() {
  try {
    const r = await fetch("/api/job?id=" + jobId);
    const d = await r.json();
    if (!d.ok) throw new Error(d.error);
    const pct = d.total ? Math.round(d.done / d.total * 100) : 0;
    $("progressFill").style.width = pct + "%";
    $("progressText").textContent =
      "已检测 " + d.done + " / " + d.total + "（" + pct + "%）" +
      (d.finished ? (d.cancelled ? " · 已停止" : " · 完成") : " · 检测中…");
    const sel = new Set(results.filter(x => x._sel).map(x => x._idx));
    results = d.results.map((x, i) => ({...x, _idx: i, _sel: sel.has(i)}));
    if (results.length) {
      $("resultCard").style.display = "block";
      $("exportCard").style.display = "block";
      render();
    }
    if (d.finished) {
      clearInterval(pollTimer);
      $("btnStart").disabled = false; $("btnCancel").disabled = true;
      toast(d.cancelled ? "已停止检测" : "检测完成，共 " + d.done + " 个");
    }
  } catch (e) {
    clearInterval(pollTimer);
    $("btnStart").disabled = false; $("btnCancel").disabled = true;
    toast("查询进度失败：" + e.message);
  }
}

/* ---------- 筛选 / 渲染 ---------- */
function filtered() {
  const mode = $("filterRes").value;
  const play = $("filterPlay").value;
  const exact = $("filterExact").value.trim().toLowerCase().replace(/[×*]/g, "x");
  const kw = $("filterText").value.trim().toLowerCase();
  let list = results.filter(r => {
    const short = Math.min(r.width, r.height);
    if (mode === "ge2160" && !(short >= 2000 || r.width >= 3800)) return false;
    if (mode === "ge1440" && short < 1300) return false;
    if (mode === "ge1080" && short < 1000) return false;
    if (mode === "eq1080" && r.quality !== "1080p") return false;
    if (mode === "ge720" && short < 700) return false;
    if (mode === "eq720" && r.quality !== "720p") return false;
    if (mode === "lt720" && !(r.width && short < 700)) return false;
    if (mode === "unknown" && !(r.ok && !r.width)) return false;
    if (mode === "failed" && r.ok) return false;
    if (play !== "all" && r.playability !== play) return false;
    if (exact && (r.width + "x" + r.height) !== exact) return false;
    if (kw && !(r.name + " " + r.group).toLowerCase().includes(kw)) return false;
    return true;
  });
  const sort = $("sortBy").value;
  if (sort === "res") list.sort((a,b) => b.width*b.height - a.width*a.height);
  else if (sort === "latency") list.sort((a,b) => (a.latency_ms||9e9) - (b.latency_ms||9e9));
  else if (sort === "name") list.sort((a,b) => a.name.localeCompare(b.name, "zh"));
  else list.sort((a,b) => a._idx - b._idx);
  return list;
}
function playBadge(r) {
  if (!r.playability) return '<span class="badge unknown">未验证</span>';
  const cls = r.playability === "可播放" ? "hd"
            : r.playability === "不可播" ? "bad" : "";
  const style = r.playability === "存疑"
    ? ' style="background:#fdf3e3;color:#b7791f;border-color:#f0dcb4"' : "";
  return '<span class="badge ' + cls + '"' + style + ' title="' +
         esc(r.play_note || "") + '">' + esc(r.playability) + "</span>" +
         (r.play_note ? ' <span class="muted">' + esc(r.play_note) + "</span>" : "");
}
function badge(r) {
  if (!r.ok) return '<span class="badge bad">' + esc(r.status) + "</span>";
  if (!r.width) return '<span class="badge unknown">未知</span>';
  const hd = Math.min(r.width, r.height) >= 1000;
  return '<span class="badge' + (hd ? " hd" : "") + '">' + esc(r.quality) + "</span>";
}
function render() {
  const ok = results.filter(r => r.ok);
  const count = q => ok.filter(r => r.quality === q).length;
  $("stats").innerHTML = [
    ["总数", results.length], ["正常", ok.length],
    ["失败", results.length - ok.length],
    ["4K", count("4K")], ["1080p", count("1080p")],
    ["720p", count("720p")],
    ["未知", ok.filter(r => !r.width).length],
    ["可播放", results.filter(r => r.playability === "可播放").length]
  ].map(([k,v]) => '<div class="stat"><b>' + v + "</b><span>" + k + "</span></div>").join("");
  const list = filtered();
  $("filterCount").textContent = "筛选后 " + list.length + " 个";
  $("selCount").textContent = "已勾选 " + results.filter(r => r._sel).length + " 个";
  $("exportCount").textContent = "将导出 " + exportList().length + " 个";
  $("tbody").innerHTML = list.map(r =>
    "<tr>" +
    '<td><input type="checkbox" data-idx="' + r._idx + '"' + (r._sel ? " checked" : "") + "></td>" +
    '<td class="name" title="' + esc(r.name) + '">' + esc(r.name) + "</td>" +
    "<td>" + esc(r.group || "-") + "</td>" +
    "<td>" + (r.width ? r.width + "×" + r.height : "-") + "</td>" +
    "<td>" + badge(r) + "</td>" +
    "<td>" + (r.bitrate ? (r.bitrate/1000).toFixed(0) + " kbps" : "-") + "</td>" +
    "<td>" + esc(r.codec || "-") + "</td>" +
    "<td>" + esc(r.status) + (r.note ? ' <span class="muted">' + esc(r.note) + "</span>" : "") + "</td>" +
    "<td>" + playBadge(r) + "</td>" +
    "<td>" + (r.latency_ms ? r.latency_ms + " ms" : "-") + "</td>" +
    '<td class="url" title="' + esc(r.url) + '">' + esc(r.url) + "</td>" +
    "</tr>").join("");
  document.querySelectorAll("#tbody input[type=checkbox]").forEach(cb => {
    cb.onchange = () => {
      results[+cb.dataset.idx]._sel = cb.checked;
      $("selCount").textContent = "已勾选 " + results.filter(r => r._sel).length + " 个";
      $("exportCount").textContent = "将导出 " + exportList().length + " 个";
    };
  });
}
["filterRes","filterPlay","filterExact","filterText","sortBy"].forEach(id =>
  $(id).addEventListener("input", render));
$("btnCctv").onclick = async () => {
  try {
    const r = await fetch("/api/standardize", {method:"POST",
      headers:{"Content-Type":"application/json"},
      body: JSON.stringify({names: results.map(x => x.name)})});
    const d = await r.json();
    let changed = 0;
    d.names.forEach((n, i) => {
      if (n !== results[i].name) { results[i].name = n; changed++; }
    });
    render();
    toast(changed ? ("已标准化 " + changed + " 个央视名称") : "没有需要标准化的央视名称");
  } catch (e) { toast("标准化失败：" + e.message); }
};
$("btnSelFiltered").onclick = () => { filtered().forEach(r => r._sel = true); render(); };
$("btnSelNone").onclick = () => { results.forEach(r => r._sel = false); render(); };

/* ---------- 导出 / 复制 ---------- */
function exportList() {
  const scope = $("exportScope").value;
  if (scope === "selected") return results.filter(r => r._sel);
  if (scope === "all") return results.slice();
  return filtered();
}
function buildExport(list, fmt) {
  if (fmt === "urls") return list.map(r => r.url).join("\n") + "\n";
  if (fmt === "m3u") {
    let out = "#EXTM3U\n";
    for (const r of list) {
      let attrs = "";
      if (r.logo) attrs += ' tvg-logo="' + r.logo + '"';
      if (r.group) attrs += ' group-title="' + r.group + '"';
      out += "#EXTINF:-1" + attrs + "," + r.name + "\n" + r.url + "\n";
    }
    return out;
  }
  if (fmt === "csv") {
    const escCsv = v => /[,"\n]/.test(v) ? '"' + String(v).replace(/"/g,'""') + '"' : v;
    let out = "﻿名称,分组,分辨率,画质,码率(kbps),编码,状态,播放验证,验证说明,耗时(ms),地址,备注\n";
    for (const r of list) out += [r.name, r.group,
      r.width ? r.width + "x" + r.height : "", r.quality,
      r.bitrate ? Math.round(r.bitrate/1000) : "", r.codec, r.status,
      r.playability || "", r.play_note || "",
      r.latency_ms, r.url, r.note].map(escCsv).join(",") + "\n";
    return out;
  }
  let out = "", lastGroup = null;
  for (const r of list) {
    if (r.group && r.group !== lastGroup) { out += r.group + ",#genre#\n"; lastGroup = r.group; }
    out += r.name + "," + r.url + "\n";
  }
  return out;
}
$("exportScope").addEventListener("input", render);
$("btnCopy").onclick = async () => {
  const list = exportList();
  if (!list.length) return toast("没有可复制的地址，先调整筛选或勾选");
  const text = buildExport(list, $("exportFmt").value);
  try {
    await navigator.clipboard.writeText(text);
  } catch (e) {
    const t = document.createElement("textarea");
    t.value = text; document.body.appendChild(t);
    t.select(); document.execCommand("copy"); t.remove();
  }
  toast("已复制 " + list.length + " 个地址");
};
$("btnDownload").onclick = () => {
  const list = exportList();
  if (!list.length) return toast("没有可导出的地址，先调整筛选或勾选");
  const fmt = $("exportFmt").value;
  const ext = {txt:"txt", m3u:"m3u", urls:"txt", csv:"csv"}[fmt];
  const blob = new Blob([buildExport(list, fmt)], {type:"text/plain;charset=utf-8"});
  const a = document.createElement("a");
  a.href = URL.createObjectURL(blob);
  a.download = "直播源导出." + ext;
  a.click();
  URL.revokeObjectURL(a.href);
  toast("已导出 " + list.length + " 个地址");
};
</script>
</body>
</html>
"""

# ---------------------------------------------------------------- 服务端

JOBS = {}
JOBS_LOCK = threading.Lock()


def start_job(sources, workers, timeout, deep, strict=False):
    job_id = uuid.uuid4().hex[:12]
    job = {"total": len(sources), "done": 0, "results": [None] * len(sources),
           "finished": False, "cancelled": False,
           "cancel": threading.Event()}
    with JOBS_LOCK:
        JOBS[job_id] = job

    def progress(done, total, _r):
        job["done"] = done

    def work():
        # run_batch 按原始顺序返回，中间结果靠 progress 计数；
        # 这里自己跑以便增量回填结果
        done = 0
        lock = threading.Lock()
        with concurrent.futures.ThreadPoolExecutor(max_workers=workers) as ex:
            futs = {ex.submit(probe_source, s, timeout, deep, strict): i
                    for i, s in enumerate(sources)}
            for fut in concurrent.futures.as_completed(futs):
                if job["cancel"].is_set():
                    job["cancelled"] = True
                    for f in futs:
                        f.cancel()
                    break
                i = futs[fut]
                try:
                    job["results"][i] = fut.result()
                except Exception as e:
                    s = sources[i]
                    job["results"][i] = {
                        "name": s.name, "url": s.url, "group": s.group,
                        "logo": s.logo, "ok": False, "width": 0, "height": 0,
                        "quality": "未知", "bitrate": 0, "codec": "",
                        "latency_ms": 0, "status": "失败",
                        "note": str(e)[:60]}
                with lock:
                    done += 1
                    job["done"] = done
        job["finished"] = True

    threading.Thread(target=work, daemon=True).start()
    return job_id


class Handler(BaseHTTPRequestHandler):
    def log_message(self, *args):
        pass

    def _json(self, obj, code=200):
        body = json.dumps(obj, ensure_ascii=False).encode("utf-8")
        self.send_response(code)
        self.send_header("Content-Type", "application/json; charset=utf-8")
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def _body(self):
        n = int(self.headers.get("Content-Length", 0) or 0)
        return json.loads(self.rfile.read(n) or b"{}")

    def do_GET(self):
        parsed = urllib.parse.urlparse(self.path)
        if parsed.path == "/":
            body = HTML_PAGE.replace("__VERSION__", VERSION) \
                .replace("__ICON__", ICON_B64).encode("utf-8")
            self.send_response(200)
            self.send_header("Content-Type", "text/html; charset=utf-8")
            self.send_header("Content-Length", str(len(body)))
            self.end_headers()
            self.wfile.write(body)
        elif parsed.path == "/api/job":
            job_id = urllib.parse.parse_qs(parsed.query).get("id", [""])[0]
            with JOBS_LOCK:
                job = JOBS.get(job_id)
            if not job:
                return self._json({"ok": False, "error": "任务不存在"}, 404)
            results = [r for r in job["results"] if r is not None]
            # 保持原始顺序：未完成的先不返回，顺序按索引
            ordered = []
            for r in job["results"]:
                if r is not None:
                    ordered.append(r)
            self._json({"ok": True, "total": job["total"],
                        "done": job["done"], "finished": job["finished"],
                        "cancelled": job["cancelled"], "results": ordered})
        else:
            self._json({"ok": False, "error": "not found"}, 404)

    def do_POST(self):
        try:
            data = self._body()
        except Exception:
            return self._json({"ok": False, "error": "请求格式错误"}, 400)
        if self.path == "/api/test":
            sources = parse_playlist(data.get("text", ""))
            if data.get("cctv_names", True):
                for src in sources:
                    src.name = standardize_cctv_name(src.name)
            if data.get("dedupe", True):
                seen, uniq = set(), []
                for s in sources:
                    if s.url not in seen:
                        seen.add(s.url)
                        uniq.append(s)
                sources = uniq
            if not sources:
                return self._json({"ok": False,
                                   "error": "没识别到直播源地址，检查一下格式"})
            if len(sources) > MAX_SOURCES:
                sources = sources[:MAX_SOURCES]
            workers = max(1, min(100, int(data.get("workers", 20))))
            timeout = max(2, min(60, int(data.get("timeout", 8))))
            job_id = start_job(sources, workers, timeout,
                               bool(data.get("deep", True)),
                               bool(data.get("strict", False)))
            self._json({"ok": True, "job_id": job_id, "total": len(sources)})
        elif self.path == "/api/cancel":
            with JOBS_LOCK:
                job = JOBS.get(data.get("job_id", ""))
            if job:
                job["cancel"].set()
            self._json({"ok": True})
        elif self.path == "/api/standardize":
            names = data.get("names", [])
            self._json({"ok": True, "names": [
                standardize_cctv_name(n) for n in names]})
        elif self.path == "/api/fetch":
            url = (data.get("url") or "").strip()
            probe_url, headers = split_probe_url(url)
            if not probe_url.startswith(("http://", "https://")):
                return self._json({"ok": False, "error": "订阅地址要是 http/https 开头"})
            r = fetch(probe_url, timeout=15, max_bytes=5 * 1024 * 1024,
                      extra_headers=headers)
            if not r["ok"]:
                return self._json({"ok": False,
                                   "error": r.get("error", "拉取失败")})
            text = r["data"].decode("utf-8", "ignore")
            self._json({"ok": True, "text": text})
        else:
            self._json({"ok": False, "error": "not found"}, 404)


def serve(port=8765, open_browser=True):
    server = None
    for p in range(port, port + 20):
        try:
            server = ThreadingHTTPServer(("127.0.0.1", p), Handler)
            port = p
            break
        except OSError:
            continue
    if server is None:
        print("端口 %d-%d 都被占用，启动失败" % (port, port + 19))
        return 1
    url = "http://127.0.0.1:%d/" % port
    print("直播源画质批量检测 v%s 已启动：%s" % (VERSION, url))
    print("关闭此窗口或按 Ctrl+C 退出。")
    if open_browser:
        threading.Timer(0.6, lambda: webbrowser.open(url)).start()
    try:
        server.serve_forever()
    except KeyboardInterrupt:
        pass
    return 0


# ---------------------------------------------------------------- 命令行

def main(argv=None):
    ap = argparse.ArgumentParser(
        description="直播源画质批量检测（零依赖）v%s" % VERSION)
    ap.add_argument("input", nargs="?",
                    help="直播源列表文件(.m3u/.txt)或订阅地址；不填则打开图形界面")
    ap.add_argument("--min-height", type=int, default=0,
                    help="只导出高度不低于此值的源，如 1080")
    ap.add_argument("--exact", default="", help="只导出精确分辨率，如 1920x1080")
    ap.add_argument("--format", choices=["txt", "m3u", "urls", "csv"],
                    default="txt", help="导出格式，默认 txt")
    ap.add_argument("-o", "--output", help="导出到文件，不填则打印到屏幕")
    ap.add_argument("--workers", type=int, default=20, help="并发数，默认 20")
    ap.add_argument("--timeout", type=int, default=8, help="单个超时秒数，默认 8")
    ap.add_argument("--no-cctv-names", action="store_true",
                    help="不标准化央视名称（默认统一成 CCTV1-综合 格式）")
    ap.add_argument("--strict", action="store_true",
                    help="严格播放验证：抓最新分片、验密钥、测速")
    ap.add_argument("--playable-only", action="store_true",
                    help="只导出严格验证为可播放的源（自动开启 --strict）")
    ap.add_argument("--no-deep", action="store_true",
                    help="不抓分片深度探测（更快，但清单没标注的测不出分辨率）")
    ap.add_argument("--port", type=int, default=8765, help="图形界面端口")
    ap.add_argument("--no-browser", action="store_true", help="不自动打开浏览器")
    args = ap.parse_args(argv)

    if not args.input:
        return serve(args.port, open_browser=not args.no_browser)

    if args.input.startswith(("http://", "https://")):
        probe_url, headers = split_probe_url(args.input)
        r = fetch(probe_url, timeout=15, max_bytes=5 * 1024 * 1024,
                  extra_headers=headers)
        if not r["ok"]:
            print("订阅拉取失败：%s" % r.get("error"))
            return 1
        text = r["data"].decode("utf-8", "ignore")
    else:
        with open(args.input, "r", encoding="utf-8-sig", errors="ignore") as f:
            text = f.read()
    sources = parse_playlist(text)
    if not args.no_cctv_names:
        for src in sources:
            src.name = standardize_cctv_name(src.name)
    if not sources:
        print("没识别到直播源地址，检查一下文件格式")
        return 1
    print("共 %d 个源，开始检测（并发 %d）…" % (len(sources), args.workers))

    def progress(done, total, r):
        res = "%dx%d" % (r["width"], r["height"]) if r["width"] else "-"
        print("[%d/%d] %-24s %-10s %s %s %s" % (
            done, total, r["name"][:24], res, r["quality"],
            r.get("playability", ""),
            "" if r["ok"] else ("(" + r["note"] + ")")))

    results = run_batch(sources, args.workers, args.timeout,
                        deep=not args.no_deep,
                        strict=args.strict or args.playable_only,
                        progress=progress)
    picked = filter_results(results, args.min_height, args.exact)
    if args.playable_only:
        picked = [r for r in picked if r.get("playability") == "可播放"]
    print("检测完成：正常 %d，失败 %d，符合条件 %d" % (
        sum(1 for r in results if r["ok"]),
        sum(1 for r in results if not r["ok"]), len(picked)))
    out = export_text(picked, args.format)
    if args.output:
        with open(args.output, "w", encoding="utf-8", newline="\n") as f:
            f.write(out)
        print("已导出到 %s" % args.output)
    else:
        print("-" * 40)
        sys.stdout.write(out)
    return 0


if __name__ == "__main__":
    sys.exit(main())
