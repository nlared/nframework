<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Icono de notificaciones: con y sin elementos.
 */
class NotificationsTest extends TestCase
{
    public function testIconWithoutItems(): void
    {
        $this->assertStringContainsString('No New Notifications', (new \Notifications())->icon());
    }

    public function testIconListsItems(): void
    {
        // Subclase: Notifications no declara $items y crearla en la instancia es obsoleto desde PHP 8.2.
        $notifications = new class extends \Notifications {
            public $items = [
                ['link' => '/a', 'title' => 'Uno', 'content' => 'Texto 1'],
                ['link' => '/b', 'title' => 'Dos', 'content' => 'Texto 2'],
            ];
        };
        $html = $notifications->icon();

        $this->assertStringContainsString('href="/a"', $html);
        $this->assertStringContainsString('Texto 2', $html);
        $this->assertStringNotContainsString('No New Notifications', $html);
    }
}
