<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * SSP config which inherits from Moodle config
 *
 * @package    auth_iomadsaml2
 * @copyright  Brendan Heywood <brendan@catalyst-au.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use auth_iomadsaml2\ssl_algorithms;
use local_iomad\iomad;

defined('MOODLE_INTERNAL') || die();

global $CFG, $DB, $iomadsaml2auth, $iomadsaml2config;

// IOMAD
$companyid = iomad::get_my_companyid(context_system::instance(), false);
if ($companyid > 0) {
    $postfix = "_$companyid";
} else {
    $postfix = "";
}

// Which IdP metadata SimpleSAMLphp may check an assertion against.
//
// Each IdP row loads only its own company's file. The old loader fell back to
// any company's file with the same URL hash (every pasted-XML IdP shares
// md5('xml')), and with no active IdP in scope it loaded every *.idp.xml on
// disk, orphans included. Either let one tenant's metadata, declaring another
// tenant's IdP entity ID with its own certificate, verify an assertion that
// the login gate then credited to the other tenant.
//
// $metadatacompanyid records the scope for the login gate (see
// \local_privacient\saml_scope_filter): the company when only that
// company's IdPs are loaded, otherwise 0. An ACS with no company bound (the
// legacy site-wide URL, or a cross-site POST with no session) loads every
// active IdP, so IdP-initiated sign-in still finds the issuer.
$metadatacompanyid = 0;
$idpentities = $iomadsaml2auth->metadataentities;
if (!empty($idpentities) && $iomadsaml2auth->idpcompanyid > 0) {
    $metadatacompanyid = (int) $iomadsaml2auth->idpcompanyid;
} else if (empty($idpentities)) {
    $idpentities = $DB->get_records('auth_iomadsaml2_idps', ['activeidp' => 1]);
}

$metadatasources = [];
foreach ($idpentities as $idpentity) {
    $file = $iomadsaml2auth->company_idp_metadata_file(
        (string) $idpentity->metadataurl,
        (int) $idpentity->companyid
    );
    if ($file === null) {
        continue;
    }
    $metadatasources[$file] = [
        'type' => 'xml',
        'file' => $file,
    ];
}

// Record the scope during ACS processing, last, after every other filter.
// Required by path rather than autoloaded: it extends a SimpleSAMLphp class,
// and a class added since Moodle's class map was cached is not found until
// caches are purged. Without the filter no session carries a scope and the
// login gate refuses every SAML sign-in, saying so in the error log.
$authprocsp = \auth_iomadsaml2\api::authproc_filters_hook();
$scopefilterfile = $CFG->dirroot . '/local/privacient/classes/saml_scope_filter.php';
if (is_readable($scopefilterfile)) {
    require_once($scopefilterfile);
    $authprocpriority = max(array_merge([99], array_keys($authprocsp))) + 1;
    $authprocsp[$authprocpriority] = [
        'class' => \local_privacient\saml_scope_filter::class,
    ];
}

$remoteip = getremoteaddr();
$baseurl = optional_param('baseurl', $CFG->wwwroot, PARAM_URL);

$config = array(
    'baseurlpath'       => $baseurl . '/auth/iomadsaml2/sp/',
    'application'       => [
      'baseURL'         => $baseurl . '/auth/iomadsaml2/sp/',
    ],
    'certdir'           => $iomadsaml2auth->get_saml2_directory() . '/',
    'debug'             => ['iomadsaml' => $iomadsaml2auth->is_debugging()],
    'logging.level'     => $iomadsaml2auth->is_debugging() ? SimpleSAML\Logger::DEBUG : SimpleSAML\Logger::ERR,
    'logging.handler'   => $iomadsaml2auth->config->logtofile ? 'file' : 'errorlog',
    'tempdir'           => $iomadsaml2auth->config->tempdir,

    // SSP has a %srcip token, but instead use $remoteip so Moodle handle's which header to use.
    'logging.format'    => '%date{%b %d %H:%M:%S} ' . $remoteip . ' %process %level %stat[%trackid] %msg',

    'loggingdir'        => $iomadsaml2auth->config->logdir,
    'logging.logfile'   => 'simplesamlphp.log',
    'showerrors'        => $CFG->debugdisplay ? true : false,
    'errorreporting'    => false,
    'debug.validatexml' => false,
    'secretsalt'        => $iomadsaml2auth->config->privatekeypass,
    'technicalcontact_name'  => !empty($CFG->supportname) ? $CFG->supportname : get_string('administrator'),
    'technicalcontact_email' => !empty($CFG->supportemail) ? $CFG->supportemail : $CFG->noreplyaddress,
    'timezone' => class_exists('core_date') ? core_date::get_server_timezone() : null,

    'session.duration'          => (int)$CFG->sessiontimeout,
    'session.datastore.timeout' => 60 * 60 * 4,
    'session.state.timeout'     => 60 * 60,

    'session.authtoken.cookiename'  => 'MDL_SSP_AuthToken',
    'session.cookie.name'     => 'MDL_SSP_SessID',
    'session.cookie.path'     => $CFG->sessioncookiepath,
    'session.cookie.domain'   => null,
    'session.cookie.secure'   => !empty($CFG->cookiesecure),
    'session.cookie.samesite' => !empty($CFG->cookiesecure) ? 'None' : null,
    'session.cookie.lifetime' => 0,

    'session.phpsession.cookiename' => null,
    'session.phpsession.savepath'   => null,
    'session.phpsession.httponly'   => true,

    'enable.http_post' => false,

    'signature.algorithm' => !empty($iomadsaml2auth->config->signaturealgorithm)
        ? $iomadsaml2auth->config->signaturealgorithm
        : ssl_algorithms::get_default_saml_signature_algorithm(),

    'metadata.sign.enable'          => $iomadsaml2auth->config->spmetadatasign ? true : false,
    'metadata.sign.certificate'     => $iomadsaml2auth->certcrt,
    'metadata.sign.privatekey'      => $iomadsaml2auth->certpem,
    'metadata.sign.privatekey_pass' => $iomadsaml2auth->config->privatekeypass,
    'metadata.sources'              => array_values($metadatasources),

    'store.type' => !empty($CFG->auth_iomadsaml2_store) ? $CFG->auth_iomadsaml2_store : '\\auth_iomadsaml2\\store',

    'proxy' => null, // TODO inherit from moodle conf see http://moodle.local/admin/settings.php?section=http for more.

    'authproc.sp' => $authprocsp,
    \auth_iomadsaml2\auth::METADATA_SCOPE_CONFIG_KEY => $metadatacompanyid,

    // TODO setting for redirect.sign.
);

// Save this in a global for later.
$iomadsaml2config = $config;

