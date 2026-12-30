<?php

/**
 *  Copyright (c) Microsoft. All rights reserved. Licensed under the MIT license.
 *  See LICENSE in the project root for license information.
 *
 *  PHP version 5
 *
 *  @category Code_Sample
 *  @package  php-connect-rest-sample
 *  @author   Ricardo Loo <ricardol@microsoft.com>
 *  @license  MIT License
 *  @link     http://github.com/microsoftgraph/php-connect-rest-sample
 */

/*! 
    @abstract The page that the user will be redirected to after 
              Azure Active Directory (AD) finishes the authentication flow.
 */
/*require_once __DIR__ . '/vendor/autoload.php';
require 'config.php';
$m = new MongoDB\Client($config['mongo_connection_string']);
use Altmetric\MongoSessionHandler;
$sessions = $m->{$config['sitedb']}->sessions;///aguassssssssssssssssssssssssssssssssssss
$handler = new MongoSessionHandler($sessions);
session_set_save_handler($handler);
session_name(str_replace('.','_',$config['cookie_domain']));
session_set_cookie_params(0, '/', $config['cookie_domain'],$config['forcehttps'],false);
session_start();
*/



function normalizar($texto)
{
	$texto = str_replace(['á', 'é', 'í', 'ó', 'ú', 'ñ', 'Ñ'], ['A', 'E', 'I', 'O', 'U', 'N', 'N'], strtoupper(trim($texto)));
	while (strpos($texto, '  ') !== false) {
		$texto = str_replace('  ', ' ', $texto);
	}
	return $texto;
}


function normalizar2($texto)
{
	$texto = strtoupper(trim($texto));
	while (strpos($texto, '  ') !== false) {
		$texto = str_replace('  ', ' ', $texto);
	}
	return $texto;
}

use Microsoft\Graph\Connect\Constants;

require 'src/Constants.php';

//print_r($config);

$provider = new \League\OAuth2\Client\Provider\GenericProvider([
	'clientId'                => $config['microsoft_oauth_client_id'],
	'clientSecret'            => $config['microsoft_oauth_client_secret'],
	'redirectUri'             => 'https://' . $_SERVER['HTTP_HOST'] . '/login-microsoft/oauth',
	'urlAuthorize'            => Constants::AUTHORITY_URL . Constants::AUTHORIZE_ENDPOINT,
	'urlAccessToken'          => Constants::AUTHORITY_URL . Constants::TOKEN_ENDPOINT,
	'urlResourceOwnerDetails' => '',
	'scopes'                  => Constants::SCOPES
]);

if ($_SERVER['REQUEST_METHOD'] === 'GET' && !isset($_GET['code']) && !isset($_GET['error'])) {
	$authorizationUrl = $provider->getAuthorizationUrl();

	// The OAuth library automaticaly generates a state value that we can
	// validate later. We just save it for now.
	$_SESSION['state'] = $provider->getState();

	header('Location: ' . $authorizationUrl);
	exit();
} elseif ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['error'])) {
	// Answer from the authentication service contains an error.
	printf('Something went wrong while authenticating: [%s] %s', htmlspecialchars((string) $_GET['error']), htmlspecialchars((string) ($_GET['error_description'] ?? '')));
} elseif ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['code'])) {
	// Validate the OAuth state parameter
	$expectedState = $_SESSION['state'] ?? '';
	unset($_SESSION['state']);
	if (!is_string($_GET['state'] ?? null) || $expectedState === '' || !hash_equals($expectedState, $_GET['state'])) {
		//  require 'common.php';
		session_destroy();
		//unset($_SESSION['state']);
		exit('State value does not match the one initially sent <a href="/" class="button">Inicio</a>');
	}

	// With the authorization code, we can retrieve access tokens and other data.
	try {
		// Get an access token using the authorization code grant
		$accessToken = $provider->getAccessToken('authorization_code', [
			'code'     => $_GET['code']
		]);
		$_SESSION['access_token'] = $accessToken->getToken();
		// The id token is a JWT token that contains information about the user
		// It's a base64 coded string that has a header, payload and signature
		$idToken = $accessToken->getValues()['id_token'];
		$decodedAccessTokenPayload = base64_decode(
			explode('.', $idToken)[1]
		);
		$jsonAccessTokenPayload = json_decode($decodedAccessTokenPayload, true);
		// The following user properties are needed in the next page
		$_SESSION['preferred_username'] = $jsonAccessTokenPayload['preferred_username'];
		$_SESSION['given_name'] = $jsonAccessTokenPayload['name'];
		// Primero por username; la coincidencia por nombre visible (editable por el usuario en Microsoft)
		// solo vincula cuentas legadas sin username, para no permitir suplantación.
		$useroauth = $m->{$config['sitedb']}->users->findOne(['username' => $jsonAccessTokenPayload['preferred_username']])
			?? $m->{$config['sitedb']}->users->findOne([
				'nombrenormalizado' => normalizar($jsonAccessTokenPayload['name']),
				'$or' => [['username' => null], ['username' => '']]
			]);
		session_regenerate_id(true);
		if (!empty($useroauth->_id)) {
			if ($useroauth->username == '') {
				$m->{$config['sitedb']}->users->updateOne(
					['_id' => $useroauth->_id],
					[
						'$set' => [
							'username' => $jsonAccessTokenPayload['preferred_username']
						]
					]
				);
				$_SESSION['user'] = (string)$useroauth->_id;
			} else {
				$m->{$config['sitedb']}->users->updateOne([
					'username' => $jsonAccessTokenPayload['preferred_username']
				], [
					'$set' => [
						'nombrecompleto' => normalizar2($jsonAccessTokenPayload['name']),
						'nombrenormalizado' => normalizar($jsonAccessTokenPayload['name']),
						'temporal' => true,
					]
				]);


				$_SESSION['user'] = (string)$useroauth->_id;
			}
			// Con 2FA activo se pide el código antes de iniciar la sesión.
			User::loginMethodAdd($_SESSION['user'], 'microsoft');
			nfTwofaChallenge($_SESSION['user']);
			session_write_close();
			if (!empty($_SESSION['login_redirect'])) {
				$redir = nfSafeRedirect($_SESSION['login_redirect']);
				unset($_SESSION['login_redirect']);
				if (strpos($redir, '/') !== 0) {
					$redir .= (str_contains($redir, '?') ? '&' : '?') . 'uid=' . encryptSessionId($_SESSION['user'], SESSION_KEY);
				}
				header('Location: ' . $redir);
				exit;
			}
			header('Location: /');
		} elseif (!User::loginCanCreate('microsoft')) {
			$_SESSION['login_error'] = $nframework->language['login_method_noaccount'];
			header('Location: /account/login');
		} else {
			if (strpos($jsonAccessTokenPayload['preferred_username'], '@uadec.edu.mx') !== false) {
				$newid = new MongoDB\BSON\ObjectID();
				$m->{$config['sitedb']}->users->insertOne([
					'nombrecompleto' => normalizar2($jsonAccessTokenPayload['name']),
					'nombrenormalizado' => normalizar($jsonAccessTokenPayload['name']),
					'temporal' => true,
					'_id' => $newid,
					'username' => $jsonAccessTokenPayload['preferred_username']
				]);
				$_SESSION['user'] = (string)$newid;
				User::loginMethodAdd($_SESSION['user'], 'microsoft');
				header('Location: /');
				echo '<a href="/">Presiona aqui para continuar</a>';
			} else {
				session_destroy();
				header('Location: /ms/logout.php');
				echo 'Esta no es una cuenta oficial<a href="/account/logout.php">Inicio</a>';
			}
		}
		exit();
	} catch (League\OAuth2\Client\Provider\Exception\IdentityProviderException $e) {
		error_log('nframework ms oauth: ' . $e->getMessage());
		echo 'Something went wrong, couldn\'t get tokens.';
		session_destroy();
		//require 'common.php';
		echo 'Intente de nuevo <a href="/" class="button">Inicio</a>';
	}
}
