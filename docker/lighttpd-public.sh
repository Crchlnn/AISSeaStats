#!/bin/sh
# Prints the public-port block for lighttpd.conf (include_shell) when AISSEASTATS_PUBLIC_LISTEN holds a port number;
# prints nothing otherwise, so that nothing more listens.
port="${AISSEASTATS_PUBLIC_LISTEN:-}"
case "$port" in
  ''|*[!0-9]*) exit 0 ;;
esac
sed "s/__PORT__/$port/" "$(dirname "$0")/lighttpd-public.conf"
