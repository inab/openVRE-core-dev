#!/bin/bash
# Start a VNC desktop on $VNC_PORT. guacd reaches it inside the openVRE Docker
# network; no port is published on the host.
set -euo pipefail

display_number="${DISPLAY#:}"

# openVRE mounts the user's data in the container:
#   /shared_data/userdata_tmp/<internalUserId>  -> workspace
#   /shared_data/public_tmp                     -> public data
ln -sfn "$VRE_DATA/userdata_tmp" "$HOME/workspace"
ln -sfn "$VRE_DATA/public_tmp" "$HOME/public"

Xvnc ":$display_number" \
    -rfbport "$VNC_PORT" \
    -geometry "$VNC_GEOMETRY" \
    -depth 24 \
    -SecurityTypes None \
    -localhost no \
    -AlwaysShared \
    -desktop "openVRE mock Guacamole tool" &
xvnc_pid=$!

# wait for the X server before starting the session
for _ in $(seq 1 50); do
    xset q >/dev/null 2>&1 && break
    sleep 0.2
done

dbus-launch --exit-with-session fluxbox &
# replace with your application
xterm -geometry 120x40 -e bash -c 'cd ~/workspace; ls -la; exec bash' &

# stop cleanly when openVRE stops the container
trap 'kill $xvnc_pid 2>/dev/null; exit 0' TERM INT
wait $xvnc_pid
