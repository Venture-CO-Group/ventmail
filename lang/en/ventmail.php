<?php

declare(strict_types=1);

/*
 | ANGOL — a REFERENCIA-nyelv (C2 · 89. kritérium).
 |
 | ## Miért az angol a referencia, ha a termék magyar cégé
 |
 | Mert a `fallback_locale` az angol, és a kulcs-teljességi tesztnek EGY forrást kell
 | tekintenie igazságnak. Ha a magyar lenne a referencia, egy magyarul hozzáadott kulcs
 | öt nyelven bukna el a teszten — ami helyes —, de egy angolul hozzáadott kulcs
 | CSENDBEN átmenne, és a magyar felületen angol szöveg jelenne meg.
 |
 | ## A HIÁNYZÓ KULCS TESZT-BUKÁS, nem futásidejű fallback
 |
 | A Laravel a hiányzó kulcs helyén a KULCSOT ÍRJA KI (`ventmail.campaign.sent`), vagy a
 | fallback nyelv szövegét. Mindkettő rosszabb, mint a hiba: egy magyar felhasználó vagy
 | egy pontot tartalmazó technikai azonosítót lát, vagy angol szöveget — és EZT SENKI NEM
 | JELENTI BE. A `LocaleCompletenessTest` ezért a hiányzó ÉS az extra kulcsot is bukásnak
 | tekinti.
 */
return [
    'app' => [
        'name' => 'ventMail',
        'tagline' => 'Email infrastructure for the Venture family',
        'workspace_switched' => 'Workspace switched.',
        'locale_switched' => 'Language updated.',
    ],

    'apiKeys' => [
        'revoked' => 'Key revoked.',
    ],
    'smtp' => [
        'revoked' => 'Credential revoked.',
    ],
    'suppressions' => [
        'added' => 'Address added to the suppression list.',
        'removed' => 'Suppression removed.',
        'missing' => 'This address is not on the suppression list.',
        'irrevocable' => 'Complaint- and unsubscribe-based suppressions cannot be removed: that is the recipient\'s will.',
    ],
    'webhooks' => [
        'deleted' => 'Endpoint deleted.',
        'replayed' => 'Delivery re-queued.',
        'alreadyDelivered' => 'This delivery already succeeded.',
    ],
    'audience' => [
        'listCreated' => 'List created.',
        'listUpdated' => 'List updated.',
        'import' => [
            'reason' => [
                'invalid_email' => 'Invalid e-mail address.',
                'missing_email' => 'The e-mail address is missing.',
                'invalid_field' => 'The value of the “:field” field does not match its type.',
                'duplicate' => 'Duplicate: the address already appeared on line :line.',
                'suppressed' => 'The address is on a suppression list.',
                'erased' => 'The address was erased on a GDPR request and cannot be imported.',
                'revoked_consent' => 'The address has withdrawn its consent.',
                'deleted_contact' => 'The contact is deleted and will not be revived.',
                'role_address' => 'Role-based address (e.g. info@), skipped.',
                'disposable_domain' => 'Disposable e-mail domain, skipped.',
                'existing_contact' => 'The contact already exists, the existing data is untouched.',
            ],
            'limit' => [
                'encoding' => 'The file encoding is not supported (UTF-16 or NUL bytes) — save it as a UTF-8 or Windows-1250 CSV.',
                'timeout' => 'Inspecting the file exceeded the time budget — upload a smaller file.',
                'line' => 'A line in the file is too long.',
                'size' => 'The file is too large.',
                'rows' => 'The file has more rows than allowed.',
                'columns' => 'The file has more columns than allowed.',
                'zip' => 'The XLSX file exceeds the decompression limit.',
                'resources' => 'Processing the file exceeded the resource limit (memory) — upload a smaller or simpler file.',
                'format' => 'The file content does not match its extension.',
                'sheet' => 'Unknown worksheet.',
                'mapping' => 'The e-mail column is not mapped.',
            ],
            'inspectBusy' => 'Another file is already being inspected in this workspace — try again in a few seconds.',
            'concurrency' => 'Enough imports are already running in this workspace — wait for one to finish.',
            'fieldLimit' => 'You have reached the limit of custom fields.',
            'pasteEmpty' => 'Paste at least one e-mail address.',
            'mappingUnknown' => 'Unknown target in the column mapping.',
            'mappingDuplicate' => 'Only one column can be mapped to a field.',
            'mappingNoEmail' => 'Map exactly one column to the e-mail address.',
            'listUnknown' => 'Unknown list.',
            'fieldExists' => 'A field with this key already exists.',
            'fieldCreated' => 'The custom field was created.',
        ],
    ],
    'templates' => [
        'saved' => 'Template saved.',
    ],
    'campaigns' => [
        'contentLocked' => 'New content can only be created for a draft campaign — unschedule a scheduled campaign first.',
        'templateNotAssignable' => 'This template is another campaign\'s own content and cannot be attached here.',
        'saved' => 'Campaign saved.',
        'schedule' => 'Campaign scheduled.',
        'unschedule' => 'Schedule removed.',
        'start' => 'Campaign started.',
        'pause' => 'Campaign paused.',
        'resume' => 'Campaign resumed.',
        'variantAdded' => 'Variant created.',
        'variantLocked' => 'No new variant while sending: the split was decided when sending started.',
        'variantRemoved' => 'Variant deleted.',
        'variantMissing' => 'No such variant — reload the page.',
    ],
    'invitations' => [
        'unavailable' => 'This invitation is no longer valid.',
        'accepted' => 'Invitation accepted.',
        'declined' => 'Invitation declined.',
    ],
    'members' => [
        'notFound' => 'Membership not found.',
        'rolesUpdated' => 'Roles updated.',
        'invited' => 'Invitation created.',
        'invitationRevoked' => 'Invitation revoked.',
        'removed' => 'Membership revoked.',
        'subAccountCreated' => 'Sub-account created.',
        'notAllowed' => 'You are not allowed to manage membership.',
        'unknownRole' => 'Unknown role: :role',
        'noRoles' => 'At least one role is required.',
        'strongerRole' => 'You cannot grant a role stronger than your own (:role); abilities you lack: :missing',
        'strongerTarget' => 'You cannot change the access of a member stronger than you; abilities you lack: :missing',
        'lastOwner' => 'The last owner of the workspace cannot be removed or demoted.',
        'foreignMember' => 'That membership belongs to another workspace.',
        'selfRemoval' => 'You cannot revoke your own membership.',
        'invalidEmail' => 'Invalid e-mail address. An invitation needs a plain ASCII local part.',
        'alreadyMember' => 'That address is already a member of this workspace.',
        'inviteConflict' => 'A concurrent request just invited this address — reload the page.',
        'subAccountNotAllowed' => 'You are not allowed to manage sub-accounts.',
        'subAccountSingleLevel' => 'The sub-account hierarchy is single-level: none can be created below a sub-account.',
        'subAccountLimit' => 'You have reached the sub-account limit (:max). Contact support if you need more.',
        'mailSubject' => 'You have been invited to the :workspace workspace',
        'mailIntro' => 'You have been invited to the :workspace ventMail workspace. Sign in as usual and your access takes effect:',
        'mailText' => "You have been invited to the :workspace ventMail workspace.\n\nSign in as usual and your access takes effect:\n:url",
    ],
    'forms' => [
        'created' => 'Form created.',
        'updated' => 'Form updated.',
        'submitLabel' => 'Subscribe',
    ],
    'storedTemplates' => [
        'activated' => 'The version is now live.',
        'unknownVersion' => 'No such version — reload the page.',
        'versionCreated' => 'New version saved.',
        'versionConflict' => 'Another request just created a version — try again.',
    ],
    'journeys' => [
        'activated' => 'Journey is active.',
        'paused' => 'Journey paused.',
        'publishInvalid' => 'The journey graph has errors — fix the highlighted nodes and try again.',
        'published' => 'Published: version :version.',
        'notActive' => 'The journey is not active.',
        'testRunTooExpensive' => 'The test run became too expensive — simplify the conditions and try again.',
        'webhookForbidden' => 'Only users who can manage webhooks may choose a webhook endpoint.',
        'triggerUnavailable' => 'This trigger is not wired yet (coming soon) — the journey would never start, so it cannot be activated.',
    ],
    'gate' => [
        'domain_unverified' => 'The sending domain is not verified.',
        'suppressed' => 'The recipient is on the suppression list.',
        'no_consent' => 'No confirmed marketing consent for this recipient.',
        'quota_exceeded' => 'The sending quota is exhausted or the account is suspended.',
        'rate_limited' => 'Rate limit reached; try again shortly.',
        'validation_risk' => 'The address failed validation risk checks.',
        'invalid_request' => 'The request does not satisfy the sending rules (recipient, channel or header).',
        'gate_error' => 'A check could not decide; the send was withheld for safety.',
        'rejected' => 'The PreSendGate rejected the send.',
    ],

    'campaign' => [
        'status' => [
            'draft' => 'Draft',
            'scheduled' => 'Scheduled',
            'sending' => 'Sending',
            'paused' => 'Paused',
            'sent' => 'Sent',
            'canceled' => 'Canceled',
        ],
        'recipients' => 'Recipients',
        'open_rate' => 'Open rate',
        'click_rate' => 'Click rate',
    ],

    'unsubscribe' => [
        'heading' => 'You have been unsubscribed',
        'body' => 'You will no longer receive marketing emails from this sender.',
        'preferences' => 'Manage your email preferences',
        'resubscribe' => 'Subscribe again',
    ],

    'preferences' => [
        'heading' => 'Email preferences',
        'intro' => 'Choose which emails you want to receive.',
        'save' => 'Save preferences',
        'saved' => 'Your preferences have been saved.',
        'unsubscribe_all' => 'Unsubscribe from everything',
    ],

    'consent' => [
        'confirm_heading' => 'Confirm your subscription',
        'confirm_body' => 'Please confirm that you want to receive emails from this sender.',
        'confirmed' => 'Thank you, your subscription is confirmed.',
        'expired' => 'This confirmation link has expired. Please sign up again.',
    ],

    'platform' => [
        'impersonation_active' => 'Support view active — read only.',
        'health' => [
            'healthy' => 'Healthy',
            'degraded' => 'Degraded',
            'down' => 'Down',
            'unknown' => 'Unknown',
        ],
        'impersonationEnded' => 'Support view closed.',
        'overrideGranted' => 'Override granted.',
        'overrideRevoked' => 'Override revoked.',
        'suppressionAdded' => 'Global suppression added.',
        'suppressionRemoved' => 'Global suppression removed.',
    ],
    'auth' => [
        'retry' => 'Sign-in did not succeed. Please try again.',
    ],
    'workspaces' => [
        'created' => 'Workspace ":name" created.',
        'limit' => 'You have reached the limit of :max workspaces you own.',
    ],
    'profile' => [
        'saved' => 'Your preferences have been saved.',
    ],
    'editor' => [
        'inUse' => 'The template is used by a running campaign or an active journey: :names. Pause or finish it first.',
        'nameTaken' => 'A template with this name already exists.',
        'deleted' => 'The template was deleted.',
        'blocksFull' => 'You can keep at most :max saved blocks — delete one first.',
        'blockDeleted' => 'The saved block was deleted.',
        'assets' => [
            'tooLarge' => 'The image is too large (max :max MB).',
            'badType' => 'Only JPG, PNG, GIF or WebP images can be uploaded.',
            'badDimensions' => 'The image must be at most :max × :max pixels.',
            'busy' => 'Another upload is in progress in this workspace — try again in a moment.',
            'quota' => 'The workspace image storage is full (max :max MB).',
            'processing' => 'Image processing is not available — the upload was refused.',
        ],
        'compliance' => [
            'missing' => 'A campaign-ready template must include a footer with: :items.',
            'items' => [
                'postal_address' => 'postal address',
                'unsubscribe' => 'unsubscribe link',
                'preferences' => 'preferences link',
            ],
        ],
        'testSend' => [
            'subjectPrefix' => '[TEST]',
            'notAllowed' => 'Test emails can only go to workspace members or seed addresses.',
            'unverifiedDomain' => 'The sender address must use a verified domain of this workspace.',
            'empty' => 'Save the template before sending a test.',
        ],
    ],
    // v1.1 · 7. modul (Platform)
    'plat' => [
        'dkimRotated' => 'New DKIM key generated — add the new record to DNS.',
        'invalidAllowlist' => 'The IP allowlist may only contain valid IP addresses or CIDR ranges (max 50).',
        'webhookUpdated' => 'Endpoint saved.',
        'webhookTestQueued' => 'Test event queued — see the delivery log for the result.',
        'webhookTestThrottled' => 'Too many test events; try again in a minute.',
        'exportThrottled' => 'Too many exports; try again in a minute.',
        'webhookInactive' => 'The endpoint is disabled — test events can only be sent to an active endpoint.',
    ],
    // v1.1 · 8. modul — analitika (PDF-riport) és workspace-branding.
    'analytics' => [
        'report' => [
            'invalidPeriod' => 'The period can be at most :days days long and cannot end after today.',
        ],
    ],
    'branding' => [
        'saved' => 'Branding saved.',
        'logoSaved' => 'Logo uploaded.',
        'logoRemoved' => 'Logo removed.',
        'validation' => [
            'color' => 'The colour must be a #RRGGBB hex code.',
            'contrast' => 'Neither white nor dark cover text is readable on this colour (WCAG 4.5 : 1) — pick a darker or lighter shade.',
            'control' => 'The text cannot contain control characters.',
            'logoType' => 'The logo must be a PNG, JPEG or WebP image (not SVG).',
            'logoSize' => 'The logo can be at most :max MB.',
            'logoDimensions' => 'The logo must be between :min and :max pixels.',
            'logoRatio' => 'The logo aspect ratio can be at most :ratio : 1.',
            'processing' => 'The image could not be processed — try another file.',
        ],
    ],
    // v1.12 — workspace-beállítások (időzóna, postai cím).
    'workspaceSettings' => [
        'saved' => 'Settings saved.',
        'applied' => 'Placeholder address replaced in :count templates.',
        'appliedPartly' => 'Replaced: :count. Skipped templates (:skipped): :names. Open them in the editor: either an active campaign or journey uses them, or their content has an error.',
        'addressMissing' => 'Save the postal address first.',
        'validation' => [
            'timezone' => 'Choose a valid time zone.',
            'length' => 'The address must be :min–:max characters long.',
            'lines' => 'The address can have at most :max lines.',
            'characters' => 'The address cannot contain control characters or merge tags.',
            'placeholder' => 'This is not a real postal address — enter your company’s actual address.',
        ],
    ],
    // v1.12 — a megerősítő levél újraküldése (`OptInMailResult`).
    'optInResend' => [
        'sent' => 'The confirmation email is on its way.',
        'already_sent' => 'This email was already sent a moment ago, so no new one was sent.',
        'capped' => 'This address has already received the allowed number of confirmation emails today. Try again tomorrow.',
        'rejected' => 'The sending checks rejected the email. Check that the domain of the list’s sender is verified.',
        'no_sender' => 'No sender is set. Add a sender address to the list.',
        'not_eligible' => 'This contact cannot be sent a confirmation email: there is no form signup in the last 30 days, they have already decided, or the address is suppressed.',
        'bulk' => 'Sent: :sent. Not sent this time: :failed. Still waiting: :remaining.',
    ],
];
