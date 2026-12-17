# Paymenter Pelican Extension

The _Pelican Server Provider_ extension for Paymenter enables seamless integration with the Pelican platform, allowing automated provisioning and management of virtual servers directly through the Paymenter panel. This extension connects your Paymenter billing and client management system with Pelican’s API, enabling users to deploy, start, stop, and manage servers within the familiar Paymenter interface.

### Key Features:

-   Full integration with the Pelican server management API
-   Automated server creation upon successful payment
-   Customizable product configuration (CPU, RAM, storage, etc.)
-   Admin-level control over templates, locations, and resource limits

This extension is ideal for hosting providers using Pelican as their infrastructure backend and looking to streamline server provisioning via the Paymenter billing system.

## Updates
Updates can be obtained here:
https://github.com/PalmarHealer/paymenter-pelican-extension

## Checkout fields

Both fields are optional and only exist when the checkout link carries a modpack, for example `?config[modpack]=aged&config[java]=Java%2021`. A plain checkout has no extra fields. If the buyer clears the modpack, both fields disappear.

-   `modpack`: a Modrinth project slug (letters, digits, `-`, `_`, `.`, up to 64 characters, starting with a letter or digit). When set, the server is created with the egg variables `TYPE=MODRINTH` and `MODRINTH_MODPACK=<slug>`.
-   `java`: the label of one of the egg's Docker images (for example `Java 21`). The server is created with that image. An unknown label, or a label without a modpack or a map, gives the egg's default image.

The Java choice only applies together with a modpack or a map. The egg lookup is cached for 10 minutes. While Pelican is unreachable, the modpack fields are dropped from checkout, and a map link keeps `map` and `version` without the Java choice, so the server gets the egg's default image.

A link can carry a world download instead, for example `?config[map]=<https URL>&config[version]=<x.y.z>&config[java]=<label>`. It declares three fields, all required:

-   `map`: an `https://` URL of the world archive, up to 255 characters.
-   `version`: the Minecraft version the world needs, such as `1.20.1` or `26.3`.
-   `java`: the same Docker image choice as above.

The server is then created with `TYPE=VANILLA`, `VERSION=<version>` and `WORLD=<url>`, so it downloads the world on its first start. This only happens when a new server is created, and only with an egg that has a `WORLD` variable, such as one based on `itzg/minecraft-server`. With any other egg, or an invalid URL or version, the fields are ignored with a warning in the log and a plain server is created. If a link carries both, the modpack wins and the map is ignored. If the buyer clears the map, all three fields disappear and the order gives a plain server.

Without the fields, servers are created exactly as before. Labels are translated in `Pelican/lang`.

## Tests

The tests in `tests/` are Paymenter feature tests. Run them from a Paymenter 1.6 checkout with dev dependencies installed and `Pelican/` in `extensions/Servers/Pelican`:

```bash
touch database/testing.sqlite
DB_CONNECTION=sqlite DB_DATABASE="$PWD/database/testing.sqlite" CACHE_STORE=array \
  vendor/bin/phpunit /path/to/this/repo/tests/PelicanCheckoutTest.php
```

To run them in Docker, mount Paymenter at `/app`, `Pelican/` at `/app/extensions/Servers/Pelican` and `tests/` at `/app/extensions/Servers/Pelican/tests`. The Pelican API is faked, so no Pelican server is needed.

## Supported Versions


| Version | Supported          |
| ------- | ------------------ |
| v1.x   | :white_check_mark: |
| > v0.9   | :x:                |

## Galery

![Screenshot 2025-04-21 010948](https://github.com/user-attachments/assets/a006536e-2bd7-405f-bb5d-eff5001c4023)

![Screenshot 2025-04-21 011645](https://github.com/user-attachments/assets/ef2c68a4-3aab-4d47-aa1a-52a35c719f58)

![Screenshot 2025-04-21 010937](https://github.com/user-attachments/assets/2d760deb-3c2d-4686-985e-c5a756be236f)

![Screenshot 2025-04-21 011816](https://github.com/user-attachments/assets/ecc48016-fed0-43e2-90f5-eb8c53752fca)
