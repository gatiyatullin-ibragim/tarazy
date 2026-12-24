# Development and CI image of the judge: Rust toolchain + the sandbox rootfs at /opt/tarazy/rootfs.
# Production images are built in phase 10; the rootfs stage is the same.

# --- sandbox root file system: compilers and interpreters, nothing else ----------------------------
FROM debian:trixie-slim@sha256:faa19aad47c2bab02ff384beff2e98af8a452d6a089015a639b502e123d48979 AS rootfs
RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends g++ python3; \
    rm -rf /var/lib/apt/lists/* /var/cache/apt/* /var/log/*; \
    # no setuid/setgid binaries: no_new_privs already neutralises them, this removes them altogether
    find / -xdev -perm /6000 -type f -exec chmod a-s {} +; \
    rm -rf /root /home /srv /mnt /media /opt; mkdir -m 0700 /root; \
    mkdir -p /work /tmp /dev /proc; chmod 1777 /tmp

# --- toolchain ------------------------------------------------------------------------------------
FROM rust:1.100.1-slim-trixie@sha256:ad7ede69a91f2774ba938f9beeb7971568f056854f269b7be7b27cfb4d72062e AS dev
RUN rustup component add clippy rustfmt
COPY --from=rootfs / /opt/tarazy/rootfs
ENV CARGO_TARGET_DIR=/cargo-target
WORKDIR /src/judge
