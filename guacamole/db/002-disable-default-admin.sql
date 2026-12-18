--
-- openVRE: users log in through Keycloak (OpenID) and openVRE creates their
-- connections. The default "guacadmin" account created by 001 is not needed:
-- disable it and replace its well-known password with a random one, so it
-- cannot be used to log in through the API once the MySQL extension is loaded.
--
UPDATE guacamole_user u
JOIN guacamole_entity e ON e.entity_id = u.entity_id
SET u.disabled      = 1,
    u.password_salt = UNHEX(SHA2(UUID(), 256)),
    u.password_hash = UNHEX(SHA2(UUID(), 256))
WHERE e.name = 'guacadmin' AND e.type = 'USER';
