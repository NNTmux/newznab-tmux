<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Category;
use App\Services\Api\ApiQueryParameters;
use App\Services\Api\V2\ApiV2Schema;
use Illuminate\Http\JsonResponse;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ApiHelpController extends BasePageController
{
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * @throws \Exception
     */
    public function index(): View
    {
        $this->setAdminPrefs();

        $this->viewData['title'] = 'Api Help';
        $this->viewData['meta_title'] = 'Api Help Topics';
        $this->viewData['meta_keywords'] = 'view,nzb,api,details,help,json,rss,atom';
        $this->viewData['meta_description'] = 'View description of the site Nzb Api.';
        $this->viewData['catClass'] = Category::class;

        return view('api.apidesc', $this->viewData);
    }

    /**
     * @throws \Exception
     */
    public function apiv2(): View
    {
        $this->setAdminPrefs();

        return view('api.apiv2desc', $this->viewData + [
            'title' => 'API v2 Help',
            'meta_title' => 'API v2 Help',
            'meta_keywords' => 'api,token,search,nzb,downloads',
            'meta_description' => 'Connect your app, try a search and check your API and download limits.',
            'parameters' => app(ApiQueryParameters::class),
        ]);
    }

    public function schema(ApiV2Schema $schema): JsonResponse
    {
        return response()->json($schema->document(), 200, [
            'Content-Disposition' => 'attachment; filename="nntmux.openapi.json"',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }

    public function postman(): BinaryFileResponse
    {
        return response()->download(base_path('docs/api-v2/nntmux_api_v2.postman_collection.json'));
    }

    public function sample(): BinaryFileResponse
    {
        return response()->download(base_path('docs/api-v2/NNTmuxClient.cs'));
    }
}
