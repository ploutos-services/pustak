"""declared_users — create the estate's declared users that this database does not hold yet.

One owner for user creation: setup/01 calls it for every declared user, and setup/04 calls it for
the declared users its groups name before it writes a membership, so a user added to the estate
file reaches a ground by the deploy's own pass rather than only by a full install.

An existing user is reported and left alone. A user is created active, with a random password no
one holds; an SSO-only user signs in at the door and never by password. The admin password, when
MODX_ADMIN_PASS is set, is the one exception, for a fresh install.
"""

import hashlib
import os
import secrets
import time


def create_declared_users(cur, users, only=None):
    """users: estate USERS rows (username, fullname, email, sso_only). only: a set of usernames to
    limit the pass to, or None for all. Returns the usernames created."""
    created = []
    for username, fullname, email, sso_only in users:
        if only is not None and username not in only:
            continue
        cur.execute("SELECT id FROM modx_users WHERE username=%s", (username,))
        if cur.fetchone():
            print(f'  user exists: {username}')
            continue
        salt = secrets.token_hex(8)
        secret = secrets.token_urlsafe(32) if sso_only else os.environ.get('MODX_ADMIN_PASS') or secrets.token_urlsafe(32)
        password_hash = hashlib.sha512((salt + secret).encode()).hexdigest()
        cur.execute(
            "INSERT INTO modx_users (username, password, salt, active, sudo, createdon) VALUES (%s, %s, %s, 1, 0, %s)",
            (username, password_hash, salt, int(time.time()))
        )
        user_id = cur.lastrowid
        cur.execute(
            "INSERT INTO modx_user_attributes (internalKey, fullname, email, address, comment) VALUES (%s, %s, %s, '', '')",
            (user_id, fullname, email)
        )
        print(f'  created user: {username} (id={user_id}, {email})')
        created.append(username)
    return created
