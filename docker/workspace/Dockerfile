FROM buildpack-deps:jammy

USER root

# Create the coder user
RUN useradd -m -s /bin/bash coder && \
    mkdir -m 0755 /nix && chown coder /nix

USER coder

# Install Nix (no apt-get required because curl and xz are present in base image)
RUN curl -L https://nixos.org/nix/install | sh -s -- --no-daemon

# Source Nix in shell profiles
RUN echo '. /home/coder/.nix-profile/etc/profile.d/nix.sh' >> /home/coder/.bashrc && \
    echo '. /home/coder/.nix-profile/etc/profile.d/nix.sh' >> /home/coder/.profile

ENV PATH="/home/coder/.nix-profile/bin:/nix/var/nix/profiles/default/bin:${PATH}"
SHELL ["/bin/bash", "-c"]

# Install dev.nix packages
COPY --chown=coder:coder dev.nix /home/coder/dev.nix
RUN source /home/coder/.nix-profile/etc/profile.d/nix.sh && \
    nix-env -f /home/coder/dev.nix -i

USER root

# Built from the pinned source tree by scripts/build-code-server.sh.
# Keep the editor immutable and keep writable state in the user's home.
COPY --chown=root:root vision-dev/ /opt/code-server/
RUN test -x /opt/code-server/bin/vision-dev && \
    ln -s /opt/code-server/bin/vision-dev /usr/bin/visionlab-server && \
    ln -s /opt/code-server/bin/vision-dev /usr/local/bin/vision-dev

USER coder
WORKDIR /home/coder
ENTRYPOINT ["/opt/code-server/bin/vision-dev"]
