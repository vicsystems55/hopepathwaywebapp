<?php

namespace Tests\Feature;

use Tests\TestCase;

class ProtectedPortalRoutesTest extends TestCase
{
    /**
     * @dataProvider protectedRouteProvider
     */
    public function test_sensitive_routes_require_authentication(string $method, string $uri): void
    {
        $response = $this->json($method, $uri);

        $response->assertUnauthorized();
    }

    public function protectedRouteProvider(): array
    {
        return [
            'users' => ['GET', '/api/users'],
            'resident records' => ['GET', '/api/residents-management'],
            'resident record deletion' => ['DELETE', '/api/residents-management/1'],
            'staff records' => ['GET', '/api/staff-records'],
            'staff profile details' => ['GET', '/api/staff-records/1'],
            'monthly supervision generation' => ['POST', '/api/admin/staff-records/1/supervisions'],
            'staff record deletion' => ['DELETE', '/api/staff-records/1'],
            'staff document upload' => ['POST', '/api/staff/documents'],
            'staff document download' => ['GET', '/api/staff-documents/1/download'],
            'course management' => ['POST', '/api/courses'],
            'performance matrix' => ['GET', '/api/performance-matrix'],
            'performance matrix expertise update' => ['PUT', '/api/performance-matrix/staff/1/courses/1'],
            'performance matrix expertise reset' => ['DELETE', '/api/performance-matrix/staff/1/courses/1'],
            'calendar event creation' => ['POST', '/api/calendar-events'],
            'calendar event update' => ['PUT', '/api/calendar-events/1'],
            'calendar event deletion' => ['DELETE', '/api/calendar-events/1'],
            'policy deletion' => ['DELETE', '/api/policies/1'],
            'staff access overview' => ['GET', '/api/admin/staff-account-links'],
            'linked staff login creation' => ['POST', '/api/admin/staff-records/1/create-login'],
            'staff account status' => ['PATCH', '/api/admin/users/1/status'],
            'password change' => ['PUT', '/api/change-password'],
            'supervision archive list' => ['GET', '/api/admin/supervision-archives'],
            'supervision archive preview' => ['POST', '/api/admin/supervision-archives/preview'],
            'supervision archive import' => ['POST', '/api/admin/supervision-archives'],
            'supervision archive details' => ['GET', '/api/admin/supervision-archives/' . str_repeat('a', 64)],
            'archived supervision session' => ['GET', '/api/admin/supervision-archives/' . str_repeat('a', 64) . '/sessions/1'],
        ];
    }
}
