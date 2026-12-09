<?php
namespace local_privacient;

defined('MOODLE_INTERNAL') || die();

use auth_iomadsaml2\auth;

/**
 * Records, in the SAML SP session, whose IdP metadata checked the assertion.
 *
 * SimpleSAMLphp keeps the issuer it verified (`saml:sp:IdP`) but not which
 * company's metadata file it verified it against. Two companies can register
 * the same IdP entity ID (two Privacient companies on one Azure tenant), so
 * the issuer alone does not always name a company.
 *
 * `auth/iomadsaml2/config/config.php` loads either one company's own IdP files
 * (the ACS was bound to that company) or every active company's, and
 * publishes which under {@see auth::METADATA_SCOPE_CONFIG_KEY}. This filter
 * runs while the ACS processes the response, in the same request, and copies
 * that value into the persistent auth data next to `saml:sp:IdP`. The login
 * gate in `auth::resolve_verified_idp()` reads both from the SP session, never
 * from anything the browser chose.
 *
 * It lives here rather than in auth_iomadsaml2 because this folder is mounted
 * into the LMS container: a new file under auth/iomadsaml2 would only reach a
 * running server with an image rebuild. config.php requires it by path,
 * because it extends a SimpleSAMLphp class and must not load before
 * SimpleSAMLphp does.
 */
class saml_scope_filter extends \SimpleSAML\Auth\ProcessingFilter {

    /**
     * Stamp the metadata scope onto the SP state that becomes the session.
     *
     * @param array $state The processing-chain state.
     */
    public function process(array &$state): void {
        // Only the SP response path carries the SP state. Anything else is
        // left unstamped, and the login gate refuses an unstamped session.
        if (!isset($state['saml:sp:State']) || !is_array($state['saml:sp:State'])) {
            return;
        }

        $scope = (int) \SimpleSAML\Configuration::getInstance()
            ->getOptionalInteger(auth::METADATA_SCOPE_CONFIG_KEY, 0);

        $state['saml:sp:State'][auth::METADATA_SCOPE_AUTHDATA_KEY] = max(0, $scope);
        $state['saml:sp:State']['PersistentAuthData'][] = auth::METADATA_SCOPE_AUTHDATA_KEY;
    }
}
