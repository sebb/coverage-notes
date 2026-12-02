# syntax=docker/dockerfile:1

FROM php:8.4-cli-alpine

LABEL org.opencontainers.image.source="https://github.com/sebb/quality-notes" \
      org.opencontainers.image.description="Track and compare code quality evolution using Git notes without third-party services." \
      org.opencontainers.image.licenses="MIT"

RUN apk add --no-cache git ca-certificates \
    && git config --system --add safe.directory '*' \
    && printf 'memory_limit=-1\n' > /usr/local/etc/php/conf.d/quality-notes.ini

COPY --chmod=0755 build/quality-notes.phar /usr/local/bin/quality-notes

WORKDIR /workspace

ENTRYPOINT ["quality-notes"]
CMD ["--help"]
