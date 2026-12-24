<?php

// The licence of the server version (docs/deployment.md, "Licence").
return [
    // Set inside the image that deploy/Dockerfile builds, and nowhere else: a development or test copy asks for none, whatever its APP_ENV.
    'required' => (bool) env('HRMS_SERVER_VERSION', false),

    // The vendor's Ed25519 public key, base64. It only checks licences: the private key that makes them never enters the repository.
    // Null until the vendor has made one; no licence is asked for before that.
    'public_key' => null,

    // The licence text the vendor sent for this server (deploy/hrms.sh licence writes it to deploy/.env).
    'text' => (string) env('HRMS_LICENCE', ''),

    // The host's /etc/machine-id, mounted there by deploy/compose.yml. The image has an /etc/machine-id of its own, the same on every server.
    'machine_id_file' => '/run/host-machine-id',
];
