<?php

use App\Domain\Identity\Actions\PlatformSessions;
use App\Domain\Identity\Models\PlatformUser;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(DatabaseTransactions::class);

test('third admin login must replace one of its own sessions', function () {
    $base = 'http://admin.atelier.test';
    $password = Str::random(32);
    $user = PlatformUser::factory()->create(['role' => 'owner', 'password' => $password]);
    $cookie = $user->panel()->cookie();
    $switch = function ($id) use ($cookie) {
        app('auth')->forgetGuards();
        $this->withCookie($cookie, $id);
    };
    $login = function () use ($switch, $user, $base, $password) {
        $switch(Str::random(40));

        return $this->post($base.'/login', ['email' => $user->email, 'password' => $password]);
    };
    $one = $login()->assertRedirect($base)->getCookie($cookie)->getValue();
    $two = $login()->assertRedirect($base)->getCookie($cookie)->getValue();
    $slots = DB::table('platform_login_slots')->where('platform_user_id', $user->id)->orderBy('slot');
    $ids = $slots->pluck('device');
    expect($ids)->toHaveCount(2);
    $three = $login()->assertRedirect($base.'/login/devices')->getCookie($cookie)->getValue();
    $switch($three);
    $this->get($base.'/security')->assertRedirect($base.'/login/devices');
    $this->get($base.'/login/devices')->assertOk()->assertSee('Two sessions active')->assertSee($ids[0])->assertDontSee($one);
    $this->post($base.'/login/devices', ['device' => (string) Str::ulid()])->assertRedirect($base.'/login/devices');
    expect($slots->pluck('device')->all())->toBe($ids->all());
    $this->post($base.'/login/devices', ['device' => $ids[0]])->assertRedirect($base);
    $switch($one);
    $this->get($base.'/security')->assertRedirect($base.'/login');
    $switch($two);
    $this->get($base.'/security')->assertOk()->assertSee('2 of 2 in use')->assertSee('This device');
    $switch($three);
    $this->get($base.'/security')->assertOk();
    $this->delete($base.'/security/device', ['device' => $ids[1]])->assertRedirect($base.'/security');
    $switch($two);
    $this->get($base.'/security')->assertRedirect($base.'/login');
    $switch($three);
    $this->post($base.'/logout')->assertRedirect($base.'/login');
    expect($slots->count())->toBe(0);
});

test('sign-in precedes device disclosure and expired admin slots are reusable', function () {
    $base = 'http://admin.atelier.test';
    $password = Str::random(32);
    $user = PlatformUser::factory()->create(['password' => $password]);
    $cookie = $user->panel()->cookie();
    $sessions = app(PlatformSessions::class);
    foreach (range(1, 3) as $attempt) {
        app('auth')->forgetGuards();
        $this->withCookie($cookie, Str::random(40));
        expect($sessions->devices($user))->toHaveCount($attempt - 1);
        $response = $this->post($base.'/login', ['email' => $user->email, 'password' => $password]);
        $response->assertRedirect($attempt < 3 ? $base : $base.'/login/devices');
        $this->withCookie($cookie, $response->getCookie($cookie)->getValue());
    }
    $other = PlatformUser::factory()->create();
    expect($sessions->remove($other, $sessions->devices($user)->first()->device))->toBeFalse();
    $this->travel(59)->minutes();
    $this->get($base.'/login/devices')->assertOk();
    $this->travel(2)->minutes();
    $this->get($base.'/login/devices')->assertRedirect($base);
    expect($sessions->devices($user))->toHaveCount(1);
});
