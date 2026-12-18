# Example interactive tool reached through Guacamole (VNC).
# Minimal desktop: replace the packages and the session started in
# entrypoint.sh with your own application.
FROM debian:bookworm-slim

ARG DEBIAN_FRONTEND=noninteractive
ARG VRE_UID=1000
ARG VRE_GID=1000

RUN apt-get update \
 && apt-get install -y --no-install-recommends \
      tigervnc-standalone-server tigervnc-tools \
      fluxbox xterm pcmanfm x11-xserver-utils dbus-x11 fonts-dejavu-core \
 && rm -rf /var/lib/apt/lists/*

# run as the uid/gid owning shared_data, so workspace files are writable
RUN groupadd -g ${VRE_GID} vre \
 && useradd -m -u ${VRE_UID} -g ${VRE_GID} -s /bin/bash vre

COPY --chown=vre:vre fluxbox/ /home/vre/.fluxbox/
COPY entrypoint.sh /entrypoint.sh
RUN chmod 755 /entrypoint.sh

USER vre
WORKDIR /home/vre
# VNC_PORT must match infrastructure.interactive_access.port in the tool document
ENV DISPLAY=:1 \
    VNC_PORT=5901 \
    VNC_GEOMETRY=1600x900 \
    VRE_DATA=/shared_data

EXPOSE 5901
ENTRYPOINT ["/entrypoint.sh"]
