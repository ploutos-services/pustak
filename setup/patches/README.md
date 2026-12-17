# Patches to third-party extras

Each file is a unified diff against the installed extra, relative to the MODx docroot, named
`<signature>-<what>.patch` for the release it was made against. `setup/install-extras.php` applies
every patch for a signature right after it installs that signature, so each install and upgrade
carries them; a re-run reports `already applied` when the file holds the patched text, and
`PATCH REFUSED` (exit 1) when the file holds neither text. A new pin carries no patch until one is
checked against the new release and renamed for it; a release that already holds the fix needs none.

## pdotools-3.1.1-pl-null-total.patch (2026-12-07)

`CoreTools::checkPermissions()` decrements `$total` for every row the reader may not list.
`$total` is `getPlaceholder(totalVar)`, which is `null` when that placeholder was never set, and
PHP 8.3+ warns on `null--` ("Decrement on type null has no effect"), one log line per hidden row.
The decrement did nothing before and does nothing now. The patch is upstream's own fix, the
`(int)` cast of commit b10c252 in github.com/modx-pro/pdoTools3, merged after
3.1.1-pl was released and in no release yet. Delete this patch when the pin moves to a release
that carries it.
