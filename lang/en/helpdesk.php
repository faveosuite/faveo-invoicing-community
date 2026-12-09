<?php

return [
    // Tokens / scopes
    'token_scope_missing' => 'This token needs one of these scopes: :scopes.',
    'token_scope_route_not_allowed' => 'This Helpdesk token cannot use this endpoint.',
    'session_only' => 'Manage Helpdesk connections from the admin panel, not with an API token.',
    'helpdesk_connections' => 'Helpdesk connections',
    'helpdesk_connections_intro' => 'Connect Faveo Helpdesk with a scoped API token. The token belongs to you, works without your password or turning off 2FA, and can only use the scopes you pick.',
    'new_connection' => 'New connection',
    'connection_name' => 'Connection name',
    'scopes' => 'Scopes',
    'owner' => 'Issued by',
    'created' => 'Created',
    'expires' => 'Expires',
    'revoke' => 'Revoke',
    'revoke_confirm' => 'Revoke this token? Faveo Helpdesk will stop working with it immediately.',
    'token_created' => 'Connection created. Copy the token now: it is shown only once.',
    'token_revoked' => 'Token revoked.',
    'token_not_found' => 'Helpdesk token not found.',
    'copy' => 'Copy',
    'copied' => 'Copied',
    'base_url' => 'Base URL',
    'token' => 'Token',
    'no_connections' => 'No Helpdesk connections yet.',
    'select_scopes' => 'Pick at least one scope.',
    'name_required' => 'Give the connection a name.',
    // Context / search
    'context_needs_one_key' => 'Give exactly one of email, mobile or client_id.',
    'context_needs_organization' => 'Give organization_id, or external_system and external_id.',
];
