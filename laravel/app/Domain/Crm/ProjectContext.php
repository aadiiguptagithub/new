<?php

namespace App\Domain\Crm;

use Illuminate\Http\Request;

/** The client and project a member has chosen to work in, kept for the session and only while they may read them. */
class ProjectContext
{
    public function __construct(private ClientProjects $directory) {}

    public function resolve(Request $request): void
    {
        $client = $request->session()->get('client_id');
        $project = $request->session()->get('project_id');
        $client = is_int($client) ? $this->directory->clientQuery()->whereKey($client)->first(['id', 'public_id', 'name']) : null;
        $project = $client !== null && is_int($project) ? $this->directory->projectQuery()->whereKey($project)->where('client_id', $client->getKey())->first(['id', 'client_id', 'lead_id', 'public_id', 'name']) : null;
        if ($client === null && ($request->session()->has('client_id') || $request->session()->has('selected_client'))) {
            $request->session()->forget(['client_id', 'selected_client']);
        }
        if ($project === null && ($request->session()->has('project_id') || $request->session()->has('selected_project'))) {
            $request->session()->forget(['project_id', 'selected_project']);
        }
        $request->attributes->set('active_client', $client);
        $request->attributes->set('active_project', $project);
    }
}
