# Changelog

## Unreleased

### Security

- Importing a media asset from a URL (`upload-media-asset`) can no longer reach internal addresses. The host has to
  resolve to public IP addresses only: loopback, private, link-local (including the cloud metadata endpoint
  169.254.169.254), CGNAT, multicast and reserved ranges are refused, also as IPv4-mapped IPv6 addresses. Redirects
  are followed by the package itself, at most 5, and every hop is checked again. The download connects to the IP
  address that was checked, so DNS rebinding cannot redirect it, and only http and https are allowed in cURL.
- Downloads are limited to 20 MiB. Larger files are refused with HTTP 413 and nothing is stored.
- New settings under `NEOSidekick.AiAssistant.mediaUpload`: `maximumFileSize` (bytes, default 20971520) and
  `allowedPrivateHosts` (host names allowed to resolve to private addresses, e.g. an intranet DAM; empty by default).
