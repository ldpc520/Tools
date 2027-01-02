// EdgeOne Pages 边缘函数：接收加密备份包 + 对象存储配置，服务端 SigV4 签名转发 PUT。
// 路由：POST /api/backup（functions 目录约定）
// 密钥只随请求进来用于签名，不落盘、不打日志。
const MAX_BODY = 2 * 1024 * 1024; // 请求体上限 2MB（2FA 备份包远小于此）
// 只允许转发到三家对象存储域名，防止函数被当成任意地址转发器
const ALLOWED_HOST = /(^|\.)(r2\.cloudflarestorage\.com|aliyuncs\.com|myqcloud\.com)$/i;
const enc = new TextEncoder();

function json(obj, status) {
  return new Response(JSON.stringify(obj), {
    status: status || 200,
    headers: { "content-type": "application/json; charset=utf-8" },
  });
}

async function sha256hex(data) {
  const h = await crypto.subtle.digest("SHA-256", typeof data === "string" ? enc.encode(data) : data);
  return [...new Uint8Array(h)].map((b) => b.toString(16).padStart(2, "0")).join("");
}

async function hmac(key, data) {
  const k = await crypto.subtle.importKey(
    "raw",
    typeof key === "string" ? enc.encode(key) : key,
    { name: "HMAC", hash: "SHA-256" },
    false,
    ["sign"]
  );
  return new Uint8Array(await crypto.subtle.sign("HMAC", k, enc.encode(data)));
}

// 由配置拼出对象存储地址（与页面端 deriveTarget 口径一致）
function targetUrl(config) {
  let endpoint = String(config.endpoint || "").trim();
  if (config.type === "r2" && config.accountId) {
    endpoint = "https://" + String(config.accountId).trim() + ".r2.cloudflarestorage.com";
  }
  if (!endpoint) return null;
  if (!/^https:\/\//i.test(endpoint)) endpoint = "https://" + endpoint.replace(/^https?:\/\//i, "");
  const bucket = String(config.bucket || "").trim();
  const path = String(config.path || "2fa-backup/backup.json").replace(/^\/+/, "");
  return new URL(endpoint.replace(/\/+$/, "") + "/" + bucket + "/" +
    path.split("/").map(encodeURIComponent).join("/"));
}

async function handle(request) {
  if (request.method !== "POST") return json({ ok: false, error: "只接受 POST" }, 405);
  const text = await request.text();
  if (text.length > MAX_BODY) return json({ ok: false, error: "备份包过大" }, 413);
  let body;
  try { body = JSON.parse(text); } catch (e) { return json({ ok: false, error: "请求不是合法 JSON" }, 400); }
  const config = body.config || {};
  const pack = body.pack;
  if (!pack || typeof pack !== "object") return json({ ok: false, error: "缺少加密备份包" }, 400);
  if (!config.bucket || !config.ak || !config.sk) {
    return json({ ok: false, error: "对象存储配置不全（Bucket/AccessKey/SecretKey）" }, 400);
  }
  let url;
  try { url = targetUrl(config); } catch (e) { url = null; }
  if (!url) return json({ ok: false, error: "对象存储地址无效（R2 填 Account ID，OSS/COS 填 Endpoint）" }, 400);
  if (url.protocol !== "https:" || !ALLOWED_HOST.test(url.hostname)) {
    return json({ ok: false, error: "只允许转发到 R2/OSS/COS 域名" }, 400);
  }
  const region = String(config.region || "auto").trim() || "auto";
  const payload = JSON.stringify(pack);
  const payloadHash = await sha256hex(payload);
  const now = new Date();
  const amzDate = now.toISOString().replace(/[:-]|\.\d{3}/g, "");
  const date = amzDate.slice(0, 8);
  // 签名头统一字母排序，host 一并参与
  const headers = {
    "content-type": "application/json",
    host: url.host,
    "x-amz-content-sha256": payloadHash,
    "x-amz-date": amzDate,
  };
  const sortedKeys = Object.keys(headers).sort();
  const signedHeaders = sortedKeys.join(";");
  const canonical = [
    "PUT",
    url.pathname,
    "",
    sortedKeys.map((k) => k + ":" + headers[k]).join("\n") + "\n",
    signedHeaders,
    payloadHash,
  ].join("\n");
  const scope = date + "/" + region + "/s3/aws4_request";
  const toSign = ["AWS4-HMAC-SHA256", amzDate, scope, await sha256hex(canonical)].join("\n");
  let k = await hmac("AWS4" + config.sk, date);
  k = await hmac(k, region);
  k = await hmac(k, "s3");
  k = await hmac(k, "aws4_request");
  const sig = [...(await hmac(k, toSign))].map((b) => b.toString(16).padStart(2, "0")).join("");
  const auth =
    "AWS4-HMAC-SHA256 Credential=" + config.ak + "/" + scope +
    ", SignedHeaders=" + signedHeaders + ", Signature=" + sig;
  const res = await fetch(url.toString(), {
    method: "PUT",
    headers: {
      "content-type": "application/json",
      "x-amz-content-sha256": payloadHash,
      "x-amz-date": amzDate,
      Authorization: auth,
    },
    body: payload,
  });
  if (!res.ok) {
    const detail = (await res.text()).slice(0, 200);
    return json({ ok: false, error: "对象存储返回 HTTP " + res.status + " " + detail }, 502);
  }
  return json({ ok: true, status: res.status });
}

// EdgeOne Pages / Pages Functions 约定入口（同时兼容 Workers 风格）
export async function onRequestPost(context) {
  return handle(context.request);
}
export async function onRequest(context) {
  return handle(context.request);
}
export default {
  async fetch(request) {
    return handle(request);
  },
};
