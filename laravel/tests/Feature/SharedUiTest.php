<?php

test('F03 both exact panel hosts render the same reusable login components', function () {
    foreach (['admin.atelier.test' => 'Platform administration', 'app.atelier.test' => 'Company workspace'] as $host => $label) {
        $this->get('http://'.$host.'/login')->assertOk()->assertSee($label)->assertSee('Welcome back')->assertSee('signin-help');
    }
    $this->get('http://forms.atelier.test/login')->assertNotFound();
    $this->get('http://untrusted.test/login')->assertNotFound();
});
