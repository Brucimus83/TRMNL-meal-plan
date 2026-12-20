FROM python:3.12-slim AS portrait
RUN pip install --no-cache-dir pillow==11.0.0
COPY app/make_portrait.py app/data/sun-tzu-portrait.jpg /work/
RUN python /work/make_portrait.py /work/sun-tzu-portrait.jpg /work/portrait.png 400

FROM python:3.12-slim
RUN useradd --system --no-create-home suntzu
WORKDIR /app
COPY app/server.py /app/
COPY --from=portrait /work/portrait.png /app/data/
USER suntzu
ENV SOURCES_URL=http://trmnl-meal-plan/api/suntzu-sources
EXPOSE 8080
HEALTHCHECK --interval=60s --timeout=5s CMD python -c "import urllib.request; urllib.request.urlopen('http://127.0.0.1:8080/healthcheck', timeout=4)"
CMD ["python", "-u", "/app/server.py"]
