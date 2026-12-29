FROM python:3.12-slim
WORKDIR /app
COPY requirements.txt .
RUN pip install --no-cache-dir -r requirements.txt
COPY main.py .
ENV QQ_BOT_APPID="" QQ_BOT_SECRET=""
CMD ["python", "main.py"]
