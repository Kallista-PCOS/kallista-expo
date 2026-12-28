<?php
// The invite code is set in Railway: PHP service > Variables > DOCTOR_INVITE_CODE
// Nothing secret is written here, so this file is safe to commit to Git.
define('DOCTOR_INVITE_CODE', trim((string) getenv('DOCTOR_INVITE_CODE')));
