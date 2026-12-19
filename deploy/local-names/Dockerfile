# Announces extra .local names for the NAS on the home network (mDNS only, never leaves the LAN).
# Uses the NAS's own avahi-daemon through its D-Bus socket, so no second mDNS responder runs.
FROM alpine:3.20
RUN apk add --no-cache avahi-tools dbus-libs
COPY announce.sh /announce.sh
RUN chmod +x /announce.sh
ENTRYPOINT ["/announce.sh"]
