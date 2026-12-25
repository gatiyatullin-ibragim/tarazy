# Judge images. Stages:
#   rootfs  the sandbox root file system: compilers and interpreters, nothing else
#   dev     Rust toolchain + rootfs, for `make judge-*` and CI (source mounted, not copied)
#   build   release binaries
#   runner  sandbox-runner + rootfs: the only privileged container (never docker.sock)
#   worker  judge-worker: unprivileged, no database credentials

FROM debian:trixie-slim@sha256:faa19aad47c2bab02ff384beff2e98af8a452d6a089015a639b502e123d48979 AS rootfs
RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends g++ python3; \
    rm -rf /var/lib/apt/lists/* /var/cache/apt/* /var/log/*; \
    # no setuid/setgid binaries: no_new_privs already neutralises them, this removes them altogether
    find / -xdev -perm /6000 -type f -exec chmod a-s {} +; \
    rm -rf /root /home /srv /mnt /media /opt; mkdir -m 0700 /root; \
    mkdir -p /work /tmp /dev /proc; chmod 1777 /tmp

FROM rust:1.100.1-slim-trixie@sha256:ad7ede69a91f2774ba938f9beeb7971568f056854f269b7be7b27cfb4d72062e AS dev
RUN rustup component add clippy rustfmt
COPY --from=rootfs / /opt/tarazy/rootfs
ENV CARGO_TARGET_DIR=/cargo-target
WORKDIR /src/judge

FROM rust:1.100.1-slim-trixie@sha256:ad7ede69a91f2774ba938f9beeb7971568f056854f269b7be7b27cfb4d72062e AS build
WORKDIR /src
COPY Cargo.toml Cargo.lock rust-toolchain.toml ./
COPY crates crates
RUN --mount=type=cache,target=/usr/local/cargo/registry \
    --mount=type=cache,target=/build-target \
    CARGO_TARGET_DIR=/build-target cargo build --release --locked --bins \
    && mkdir /out && cp /build-target/release/sandbox-runner /build-target/release/judge-worker /build-target/release/judge /out/

FROM debian:trixie-slim@sha256:faa19aad47c2bab02ff384beff2e98af8a452d6a089015a639b502e123d48979 AS runner
COPY --from=rootfs / /opt/tarazy/rootfs
COPY --from=build /out/sandbox-runner /out/judge /usr/local/bin/
COPY languages /etc/tarazy/languages
CMD ["sandbox-runner", "--config", "/etc/tarazy/runner.toml"]

FROM debian:trixie-slim@sha256:faa19aad47c2bab02ff384beff2e98af8a452d6a089015a639b502e123d48979 AS worker
RUN groupadd -g 10001 judge && useradd -u 10001 -g 10001 -M -d /nonexistent -s /usr/sbin/nologin judge \
    && mkdir -p /var/cache/tarazy/tests && chown judge:judge /var/cache/tarazy/tests
COPY --from=build /out/judge-worker /usr/local/bin/
COPY languages /etc/tarazy/languages
USER 10001:10001
CMD ["judge-worker"]
