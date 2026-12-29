# -*- coding: utf-8 -*-
"""官方 QQ 机器人（QQ 开放平台 / botpy SDK）。

功能：
- 群里 @机器人：按指令回复（菜单/时间/一言/echo）
- 私聊机器人：同样指令
- 未知指令：回菜单提示

配置：同目录 config.yaml 填 appid / secret（在 q.qq.com 创建机器人后获取）。
运行：pip install -r requirements.txt && python main.py
"""
import datetime
import os
import random
import re
import urllib.parse
import urllib.request
import html as _html
import base64
import json

import botpy
from botpy import logging
from botpy.message import GroupMessage, Message

_log = logging.get_logger()

YIYAN = [
    "风与车轮之间，都是自由。",
    "慢慢来，比较快。",
    "今天也要好好吃饭。",
    "路虽远，行则将至。",
]

MENU = (
    "🤖 我在！可用指令：\n"
    "菜单 —— 显示本菜单\n"
    "时间 —— 当前北京时间\n"
    "一言 —— 随机一句话\n"
    "echo 内容 —— 原样回复\n"
    "搜 关键词 —— 联网搜索（必应）"
)



def web_search(query: str) -> str:
    url = "https://www.bing.com/search?q=" + urllib.parse.quote(query)
    req = urllib.request.Request(url, headers={"User-Agent": "Mozilla/5.0 (Windows NT 10.0; Win64; x64)"})
    try:
        page = urllib.request.urlopen(req, timeout=15).read().decode("utf-8", "ignore")
    except Exception as e:
        return "搜索失败：" + str(e)
    items = re.findall(r'<li class="b_algo".*?</li>', page, re.S)[:5]
    out = []
    for it in items:
        m = re.search(r'<h2[^>]*><a[^>]*href="([^"]+)"[^>]*>(.*?)</a>', it, re.S)
        if not m:
            continue
        title = _html.unescape(re.sub(r"<[^>]+>", "", m.group(2))).strip()
        sn = re.search(r"<p[^>]*>(.*?)</p>", it, re.S)
        desc = _html.unescape(re.sub(r"<[^>]+>", "", sn.group(1))).strip() if sn else ""
        link = _html.unescape(m.group(1))
        um = re.search(r"[?&]u=a1([A-Za-z0-9_\-=]+)", link)
        if um:
            try:
                link = base64.urlsafe_b64decode(um.group(1) + "==").decode()
            except Exception:
                pass
        out.append(f"🔎 {title}\n{desc[:120]}\n{link}")
    return "\n\n".join(out) if out else "没搜到结果，换个关键词试试。"


def ai_chat(prompt: str) -> str:
    base = os.environ.get("AI_BASE_URL", "").rstrip("/")
    key = os.environ.get("AI_API_KEY", "")
    model = os.environ.get("AI_MODEL", "gpt-4o-mini")
    if not base:
        return "没听懂这个指令，发「菜单」看看我会什么。（AI 未配置）"
    body = json.dumps({
        "model": model,
        "messages": [
            {"role": "system", "content": "你是QQ群机器人健哥，回答简洁友好，用中文。"},
            {"role": "user", "content": prompt},
        ],
    }).encode()
    req = urllib.request.Request(base + "/chat/completions", data=body, headers={
        "Content-Type": "application/json",
        "Authorization": "Bearer " + key,
    })
    try:
        resp = json.loads(urllib.request.urlopen(req, timeout=60).read())
        return resp["choices"][0]["message"]["content"].strip()
    except Exception as e:
        return "AI 接口出错：" + str(e)

def handle_text(text: str) -> str:
    text = (text or "").strip()
    # 去掉 @机器人 的占位
    if text.startswith("<@"):
        text = text.split(">", 1)[-1].strip()
    if text in ("", "菜单", "help", "帮助"):
        return MENU
    if text == "时间":
        now = datetime.datetime.now(datetime.timezone(datetime.timedelta(hours=8)))
        return "🕐 北京时间：" + now.strftime("%Y-%m-%d %H:%M:%S")
    if text == "一言":
        return "💬 " + random.choice(YIYAN)
    if text in ("测试AI", "测试ai", "模型状态"):
        return "🤖 AI 回复：" + ai_chat("回复两个字：正常")
    if text.startswith("搜"):
        q = text[1:].strip(" ：:")
        return web_search(q) if q else "搜后面要带关键词哦，如：搜 广州天气"
    if text.lower().startswith("echo"):
        return text[4:].strip() or "echo 后面要带内容哦"
    return ai_chat(text)


class MyClient(botpy.Client):
    async def on_ready(self):
        _log.info("机器人 [%s] 已上线", self.robot.name)
        base = os.environ.get("AI_BASE_URL", "")
        if base:
            _log.info("AI 配置：%s 模型 %s，正在测试连接...", base, os.environ.get("AI_MODEL", "gpt-4o-mini"))
            _log.info("AI 测试结果：%s", ai_chat("回复两个字：正常")[:100])
        else:
            _log.info("AI 未配置（AI_BASE_URL 为空），只有指令功能")

    async def on_group_at_message_create(self, message: GroupMessage):
        reply = handle_text(message.content)
        await message.reply(content=reply)

    async def on_c2c_message_create(self, message: Message):
        reply = handle_text(message.content)
        await message.reply(content=reply)


def load_config():
    path = os.path.join(os.path.dirname(os.path.abspath(__file__)), "config.yaml")
    cfg = {}
    if os.path.exists(path):
        for line in open(path, encoding="utf-8"):
            line = line.strip()
            if line and not line.startswith("#") and ":" in line:
                k, v = line.split(":", 1)
                cfg[k.strip()] = v.strip().strip('"').strip("'")
    appid = cfg.get("appid") or os.environ.get("QQ_BOT_APPID", "")
    secret = cfg.get("secret") or os.environ.get("QQ_BOT_SECRET", "")
    if not appid or not secret or "在这里填" in appid:
        raise SystemExit("请先在 config.yaml 填 appid 和 secret（q.qq.com 创建机器人后获取）")
    return appid, secret


if __name__ == "__main__":
    appid, secret = load_config()
    intents = botpy.Intents(public_messages=True)
    client = MyClient(intents=intents)
    client.run(appid=appid, secret=secret)
