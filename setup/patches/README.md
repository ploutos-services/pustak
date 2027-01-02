# Patches to third-party extras

Each file is a unified diff against the installed extra, relative to the MODx docroot, named
`<signature>-<what>.patch` for the release it was made against. `setup/install-extras.php` applies
every patch for a signature right after it installs that signature, so each install and upgrade
carries them; a re-run reports `already applied` when the file holds the patched text, and
`PATCH REFUSED` (exit 1) when the file holds neither text. A new pin carries no patch until one is
checked against the new release and renamed for it; a release that already holds the fix needs none.

There is no patch now.
