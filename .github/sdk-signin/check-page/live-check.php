<?php

/**
 * A test-only page for the sign-in tests: does a live lookup (forceApi) show a change made in Kinde, while the
 * saved token still shows the old value? playground.sh adds this route when CHECK_PAGE=1, from outside the SDK
 * checkout, so it works on any commit and nothing is added to the SDK or its playground.
 *
 *   /sdk-live-check?flag=KEY&permission=KEY&role=KEY[&live=1]
 *
 * Each line is read two ways: "call" passes forceApi to the has...() method; "client" sets it on the client and
 * uses the getters. Token values are never shown.
 *
 * A flag is "unreadable" when the SDK says it exists but its value is neither true nor false. That is a fault in the
 * SDK's live lookup: the decoder turns every flag value into an empty object.
 */

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Kinde\KindeSDK\KindeClientSDK;

Route::get('/sdk-live-check', function (Request $request, KindeClientSDK $kinde) {
    if (!$kinde->isAuthenticated) {
        return redirect('/');
    }
    $live = $request->boolean('live');
    $key = fn (string $name) => preg_replace('/[^A-Za-z0-9_:.-]/', '', (string) $request->query($name, ''));
    $flag = $key('flag') ?: 'dark_mode';
    $permission = $key('permission') ?: 'sdk_live';
    $role = $key('role') ?: 'sdk_live';

    $read = function (callable $f): array {
        try {
            $x = $f();
            return [is_string($x) ? $x : ($x ? 'on' : 'off'), ''];
        } catch (\Throwable $e) {
            return ['error', substr($e->getMessage(), 0, 200)];
        }
    };

    $call = [
        'flag' => $read(function () use ($kinde, $flag, $live) {
            $is = fn ($condition) => $kinde->hasFeatureFlags([$condition], $live);
            if ($is(['flag' => $flag, 'value' => true])) {
                return 'on';
            }
            return $is($flag) && !$is(['flag' => $flag, 'value' => false]) ? 'unreadable' : 'off';
        }),
        'permission' => $read(fn () => $kinde->hasPermissions([$permission], $live)),
        'role' => $read(fn () => $kinde->hasRoles([$role], $live)),
    ];

    $before = $kinde->forceApi;
    $kinde->forceApi = $live;
    $client = [
        'flag' => $read(function () use ($kinde, $flag) {
            $flags = $kinde->getClaim('feature_flags')['value'] ?? [];
            if (!isset($flags[$flag])) {
                return 'off';
            }
            $value = $kinde->getFlag($flag)['value'];
            return is_bool($value) ? $value : 'unreadable';
        }),
        'permission' => $read(fn () => in_array($permission, $kinde->getPermissions()['permissions'] ?? [], true)),
        'role' => $read(fn () => in_array($role, array_column($kinde->getRoles(), 'key'), true)),
    ];
    $kinde->forceApi = $before;

    $names = ['flag' => $flag, 'permission' => $permission, 'role' => $role];
    $rows = '';
    foreach ($names as $kind => $name) {
        $rows .= sprintf(
            '<tr data-kind="%s" data-call="%s" data-client="%s" data-error="%s"><td>%s</td><td>%s</td><td>%s</td><td>%s</td></tr>',
            $kind, $call[$kind][0], $client[$kind][0], e(trim($call[$kind][1] . ' ' . $client[$kind][1])),
            ucfirst($kind), e($name), $call[$kind][0], $client[$kind][0]
        );
    }
    $user = $kinde->getUserDetails();
    $session = session('kinde_user') ?? [];
    $hidden = '';
    foreach ($names as $kind => $name) {
        $hidden .= '<input type="hidden" name="' . $kind . '" value="' . e($name) . '">';
    }

    return response('<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>SDK live check</title><style>
body{font:16px/1.5 system-ui,sans-serif;max-width:760px;margin:0 auto;padding:40px 20px;background:rgb(255,255,255);color:rgb(17,17,17)}
body.dark{background:rgb(17,17,17);color:rgb(255,255,255)}
td,th{text-align:left;padding:4px 16px 4px 0}</style></head>
<body class="' . ($call['flag'][0] === 'on' ? 'dark' : 'light') . '"><h1>SDK live check</h1>
<p>Signed in as <span id="user">' . e($user['email'] ?? '') . '</span>. App session: <span id="session">' . e($session['email'] ?? '') . '</span>.
Organisation: <span id="org">' . e($kinde->getOrganization()['orgCode'] ?? '') . '</span></p>
<form method="get">' . $hidden . '<label><input type="checkbox" id="live" name="live" value="1" onchange="this.form.submit()"'
        . ($live ? ' checked' : '') . '> Live: ask Kinde now (forceApi), instead of reading the saved token</label></form>
<table><tr><th>What</th><th>Key</th><th>Set on the call</th><th>Set on the client</th></tr>' . $rows . '</table>
<p><a href="/dashboard">Dashboard</a></p></body></html>');
});
