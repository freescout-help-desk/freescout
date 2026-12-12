# Security Policy

Read about **[FreeScout's Security](https://freescout.net/security/)**.

## Reporting a Vulnerability

  * Report a security vulnerability in the **Application Core**: https://github.com/freescout-help-desk/freescout/security/advisories
  * Report a security vulnerability in a **Module**: https://freescout.net/contact-us/

## Guidelines

  * One issue per Advisory — do not put several issues into one Advisory (GitHub will not assign a CVE to such an Advisory).
  * No need to spam in comments to Advisory — your account will be banned.
  * If you found an issue related to the "Manage » Settings » Customer Visibility" option (`APP_LIMIT_USER_CUSTOMER_VISIBILITY=true`) OR non-admins seeing customers when creating conversations OR customers email addresses being visible via `ajaxSearch()` — make sure to read the [FAQ](https://github.com/freescout-help-desk/freescout/wiki/FAQ#is-it-possible-to-have-separate-contactscustomers-per-mailbox).
  * Support agents are allowed to move conversations to any mailbox, even to ones they don't have access to.
  * Drafts are viewable/discardable by any member of the mailbox where they are created.
  * The merge function does not require users to have "delete" permissions.
  * FreeScout loads external images in received emails, and there is a Module allowing to disable loading external images: https://freescout.net/module/block-external-images/.