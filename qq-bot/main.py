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
    "echo 内容 —— 原样回复"
)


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
    if text.lower().startswith("echo"):
        return text[4:].strip() or "echo 后面要带内容哦"
    return "没听懂这个指令，发「菜单」看看我会什么。"


class MyClient(botpy.Client):
    async def on_ready(self):
        _log.info("机器人 [%s] 已上线", self.robot.name)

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
