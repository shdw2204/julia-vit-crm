# Authentication module v0.2

## Implemented flow in this scaffold
- Student registration with full name, email and password (minimum 10 characters).
- Email verification link (24-hour expiry; only token hash stored).
- Account remains `pending` until teacher approval.
- Login by email/password.
- Teacher second factor: six-digit email code, 10-minute expiry.
- Password reset link (60-minute expiry; only token hash stored).
- Login attempt log and simple threshold of 10 failed attempts per email/IP in 15 minutes.
- Session registry, session rotation on successful login, logout revocation.

## Important prerequisites and known gaps
- A first active teacher account must be provisioned securely before student registration is enabled. No public teacher self-registration is provided.
- Teacher approval/rejection UI and service are not yet implemented; an administrator must change the pending account status through a controlled process until that module is built.
- The session registry is written, but per-request revocation enforcement and a UI for viewing/revoking other sessions are still pending.
- The login throttling here is a first-pass implementation, not a production-grade atomic rate limiter.
- SMTP credentials must be configured in `.env`, never committed to Git.
- Test migrations and mail delivery on a local development environment before deployment.
- This module has not yet been integration-tested against a live MySQL/CodeIgniter installation.

## Filter registration
The `auth` route filter alias is registered in `app/Config/Filters.php`.
CSRF protection is enabled globally for incoming requests.
