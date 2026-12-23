"""octoDNS source for names set with "Local DNS Record" on UniFi client devices.

UniFi keeps these on the device, not with the other DNS records, so
octodns-unifi doesn't see them. Read-only. Use it next to octodns-unifi:

    providers:
      dad-devices:
        class: unifi_device_names.UnifiDeviceNames
        host: 192.168.0.1
        api_key: env/UNIFI_API_KEY
        verify_ssl: false

This file has to be on PYTHONPATH when octodns-sync runs.
"""
import logging
from collections import defaultdict

import requests
from octodns.record import Record
from octodns.source.base import BaseSource

__version__ = "0.1.0"


class UnifiDeviceNames(BaseSource):
    SUPPORTS_GEO = False
    SUPPORTS_DYNAMIC = False
    SUPPORTS = {"A"}

    def __init__(self, id, host, api_key, site="default", verify_ssl=True, default_ttl=3600):
        self.log = logging.getLogger(f"UnifiDeviceNames[{id}]")
        super().__init__(id)
        # Undocumented endpoint: every device UniFi knows about, online or not.
        self.url = f"https://{host}/proxy/network/api/s/{site}/rest/user"
        self.default_ttl = default_ttl
        self.session = requests.Session()
        self.session.headers["X-API-KEY"] = api_key
        self.session.verify = verify_ssl
        if not verify_ssl:
            self.session.trust_env = False  # otherwise REQUESTS_CA_BUNDLE turns checking back on
            requests.packages.urllib3.disable_warnings()

    def _devices(self):
        r = self.session.get(self.url, timeout=30)
        r.raise_for_status()  # an error stops the run, so nothing gets deleted
        devices = r.json()["data"]
        if not any("local_dns_record_enabled" in d for d in devices):
            # Don't mistake a changed API for "all the names were removed".
            raise RuntimeError(
                "UniFi's device list has no Local DNS Record settings. Either the API changed, "
                "or no device uses the option and this source can be removed."
            )
        return devices

    def populate(self, zone, target=False, lenient=False):
        before = len(zone.records)
        already = {(r.name, r._type) for r in zone.records}
        names = defaultdict(set)
        for d in self._devices():
            name = (d.get("local_dns_record") or "").strip().lower().rstrip(".")
            if not (d.get("local_dns_record_enabled") and name):
                continue
            if not (d.get("use_fixedip") and d.get("fixed_ip")):
                self.log.warning("populate: skipping %s, its device has no fixed IP", name)
            elif "." not in name:
                self.log.warning("populate: skipping %s, it has no domain", name)
            elif zone.owns("A", name + "."):
                names[zone.hostname_from_fqdn(name + ".")].add(d["fixed_ip"])
        for name, ips in names.items():
            if (name, "A") in already or (name, "CNAME") in already:
                self.log.warning("populate: %s is also a normal DNS record, using that", name)
                continue
            data = {"type": "A", "ttl": self.default_ttl, "values": sorted(ips)}
            zone.add_record(Record.new(zone, name, data, source=self, lenient=lenient), lenient=lenient)
        self.log.info("populate:   found %s records", len(zone.records) - before)
