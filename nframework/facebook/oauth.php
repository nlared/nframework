<?php
//require 'include.php';

$provider = new \League\OAuth2\Client\Provider\Facebook([
    'clientId'           => $config['facebook_oauth_client_id'],
    'clientSecret'       => $config['facebook_oauth_client_secret'],
    'redirectUri'        => 'https://' . $config['cookie_domain'] . '/login-facebook/oauth',
    'graphApiVersion'    => 'v2.10',
]);

if (!isset($_GET['code'])) {
    // If no authorization code, get one
    $authUrl = $provider->getAuthorizationUrl([
        'scope' => ['email'],
    ]);
    $_SESSION['oauth2state'] = $provider->getState();
    //echo '<a href="' . $authUrl . '">Log in with Facebook!</a>';
    header('Location: ' . $authUrl);
    exit;
} elseif (empty($_GET['state']) || empty($_SESSION['oauth2state']) || !is_string($_GET['state']) || !hash_equals($_SESSION['oauth2state'], $_GET['state'])) {
    unset($_SESSION['oauth2state']);
    echo 'Invalid state.';
    exit;
}
unset($_SESSION['oauth2state']);

// Get an access token (using the authorization code grant)
$token = $provider->getAccessToken('authorization_code', [
    'code' => $_GET['code'],
]);

// Optional: Look up user profile data
try {
    $user = $provider->getResourceOwner($token);
    //printf('Hello %s!', $user->getFirstName());


    if (empty($user->getEmail())) {
        exit('Facebook no proporcionó un email.');
    }
    session_regenerate_id(true);
    $useroauth = $m->{$config['sitedb']}->users->findOne(['username' => $user->getEmail()]);
    if (!empty($useroauth->_id)) {
        $_SESSION['user'] = (string)$useroauth->_id;
    } elseif (!User::loginCanCreate('facebook')) {
        $_SESSION['login_error'] = $nframework->language['login_method_noaccount'];
        header('Location: /account/login');
        exit;
    } else {
        $newid = new MongoDB\BSON\ObjectID();
        $doc = [
            '_id' =>    $newid,
            'username' => $user->getEmail(),
            'name' => $user->getName(),
        ];
        $m->{$config['sitedb']}->users->insertOne($doc);
        $_SESSION['user'] = (string)$newid;
    }
    // Con 2FA activo se pide el código antes de iniciar la sesión.
    User::loginMethodAdd($_SESSION['user'], 'facebook');
    nfTwofaChallenge($_SESSION['user']);


    $_SESSION['oauth'] = [
        'provider' => 'facebook',
        'picture' => $user->getPictureUrl(),
        'name' => $user->getName(),
        'token' => $token,
        //'tokenExpires'=>$user->getExpires(),
    ];
    session_write_close();
    // Redirect to profile page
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
    /*echo '<pre>';
    var_dump($user); // User details
    echo '</pre>';*/
} catch (\Exception $e) {
    exit('Failed to get user details.');
}
/*
// Interact with an API on the user's behalf
echo '<pre>';
var_dump($token->getToken()); // Access token
var_dump($token->getExpires()); // Expiration time (epoch)
echo '</pre>';
//*/