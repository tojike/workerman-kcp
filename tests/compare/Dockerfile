FROM docker-kcp-server:latest
RUN apt-get update -qq \
    && apt-get install --no-install-recommends -y -qq iproute2 > /dev/null \
    && rm -rf /var/lib/apt/lists/*
