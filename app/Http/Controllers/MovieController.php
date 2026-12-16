<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\TrendingMediaType;
use App\Enums\TrendingRange;
use App\Models\Category;
use App\Services\MovieBrowseService;
use App\Services\MovieService;
use App\Services\Trending\TrendingService;
use App\Support\MovieReleaseFilters;
use App\Support\TrailerUrl;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class MovieController extends BasePageController
{
    protected MovieBrowseService $movieBrowseService;

    protected MovieService $movieService;

    public function __construct(MovieBrowseService $movieBrowseService, MovieService $movieService)
    {
        parent::__construct();
        $this->movieBrowseService = $movieBrowseService;
        $this->movieService = $movieService;
    }

    /**
     * @throws \Exception
     */
    public function showMovies(Request $request, string $id = ''): mixed
    {
        if ($request->has('imdb')) {
            $imdb = $this->scalarInput($request, 'imdb');
            if (! preg_match('/^(?:tt)?(\d+)$/iD', $imdb, $matches) || ! imdb_id_is_valid($matches[1])) {
                return redirect()->route('Movies')->with('error', 'Movie not found');
            }

            return redirect()->route('movie.view', ['imdbid' => $matches[1]]);
        }

        $moviecats = Category::getChildren(Category::MOVIE_ROOT)->map(
            static fn ($category) => ['id' => (int) $category->id, 'title' => $category->title]
        );
        $selected = $moviecats->firstWhere('title', $id)
            ?? $moviecats->firstWhere('id', $this->integerInput($request, 't', Category::MOVIE_ROOT));
        $category = $selected['id'] ?? Category::MOVIE_ROOT;
        $filters = MovieBrowseService::catalogFilters($request);
        $page = $this->resolvePage($request);
        $perPage = max(1, (int) config('nntmux.items_per_cover_page'));
        $offset = $this->paginationOffset($page, $perPage);
        $ordering = $this->movieBrowseService->getMovieOrdering();
        $orderby = $this->resolveOrderBy($request, $ordering);
        $query = $filters + array_filter(['t' => $selected['id'] ?? null, 'ob' => $orderby]);

        $rows = $this->movieBrowseService->getMovieRange($page, [$category], $offset, $perPage, $orderby, -1, (array) $this->userdata->categoryexclusions);
        $total = $rows->first()->_totalcount ?? 0;
        if ($rows->isEmpty() && $page > 1) {
            return redirect()->route('Movies', $query);
        }
        $movies = $rows->map(static function ($row) {
            // Never mutate the cached models with request-specific URLs or HTML.
            $movie = clone $row;
            foreach (['genre', 'actors', 'director'] as $field) {
                $movie->$field = makeFieldLinks($movie, $field, 'movies');
            }
            $movie->cover = getReleaseCover($movie);

            return $movie;
        });

        return view('movies.index', $this->viewData + $filters + [
            'catlist' => $moviecats,
            'ordering' => $ordering,
            'category' => $category,
            'categorytitle' => $selected['title'] ?? '',
            'filters' => $filters,
            'catalogQuery' => $query,
            'ratings' => range(1, 9),
            'genres' => $this->movieBrowseService->getGenres(),
            'years' => range(now()->year + 1, 1900),
            'results' => $this->paginate($movies, $total, $perPage, $page, route('Movies'), $query),
            'meta_title' => 'Browse Movies',
            'meta_description' => 'Browse for Movies',
            'movie_layout' => $this->userdata->movie_layout ?? 2,
        ]);
    }

    /**
     * Show a single movie with all its releases
     *
     * @throws \Exception
     */
    public function showMovie(Request $request, string $imdbid): mixed
    {
        // Get movie info
        $movieInfo = $this->movieService->getMovieInfo($imdbid);

        if (! $movieInfo) {
            return redirect()->route('Movies')->with('error', 'Movie not found');
        }

        // Convert Eloquent model to array
        $movieArray = $movieInfo->toArray();

        // Ensure we have at least the basic fields
        if (empty($movieArray['title'])) {
            $movieArray['title'] = 'Unknown Title';
        }
        if (empty($movieArray['imdbid'])) {
            $movieArray['imdbid'] = $imdbid;
        }

        // Only process fields if they exist and are not empty
        if (! empty($movieArray['genre'])) {
            $movieArray['genre'] = makeFieldLinks($movieArray, 'genre', 'movies');
        }
        if (! empty($movieArray['actors'])) {
            $movieArray['actors'] = makeFieldLinks($movieArray, 'actors', 'movies');
        }
        if (! empty($movieArray['director'])) {
            $movieArray['director'] = makeFieldLinks($movieArray, 'director', 'movies');
        }

        // Add cover image URL using helper function
        $movieArray['cover'] = getReleaseCover($movieArray);
        $movieArray['trailer_url'] = TrailerUrl::watchUrl($movieArray['trailer'] ?? null);

        $filters = MovieReleaseFilters::fromRequest($request);
        $releases = $this->movieBrowseService->getMovieReleases(
            $movieArray['imdbid'], (array) $this->userdata->categoryexclusions, $filters, $this->resolvePage($request)
        );
        if ($releases->isEmpty() && $releases->currentPage() > 1) {
            return redirect()->to($releases->url(1));
        }

        $this->viewData = array_merge($this->viewData, [
            'movie' => $movieArray,
            'following' => $this->userdata->watchlistItems()->where('imdbid', $movieArray['imdbid'])->exists(),
            'releases' => $releases,
            'releaseFilters' => $filters,
            'meta_title' => ($movieArray['title'] ?? 'Movie').' - Movie Details',
            'meta_keywords' => 'movie,details,releases',
            'meta_description' => 'View all releases for '.($movieArray['title'] ?? 'this movie'),
        ]);

        return view('movies.viewmoviefull', $this->viewData);
    }

    /**
     * @return JsonResponse|View
     */
    public function showTrailer(Request $request)
    {
        $movieId = $this->scalarInput($request, 'id');
        if ($movieId !== '' && ctype_digit($movieId)) {
            $mov = $this->movieService->getMovieInfo($movieId);

            if (! $mov) {
                return response()->json(['message' => 'There is no trailer for this movie.'], 404);
            }

            $mov['trailer_url'] = TrailerUrl::watchUrl($mov['trailer'] ?? null);
            $modal = $request->has('modal');

            $viewData = [
                'movie' => $mov,
            ];

            // Return different views for modal vs full page
            if ($modal) {
                return view('movies.trailer-modal', $viewData);
            }

            $this->viewData = array_merge($this->viewData, [
                'movie' => $mov,
                'title' => 'Info for '.$mov['title'],
                'meta_title' => '',
                'meta_keywords' => '',
                'meta_description' => '',
            ]);

            return view('movies.viewmovietrailer', $this->viewData);
        }

        return response()->json(['message' => 'Invalid movie ID.'], 400);
    }

    /**
     * Show the trending movies chart: the movies most users grabbed in the chosen time range.
     */
    public function showTrending(Request $request, TrendingService $trending): mixed
    {
        $range = TrendingRange::fromInput($request->query('range'));

        $this->viewData = array_merge($this->viewData, [
            'trendingMovies' => $trending->top(
                TrendingMediaType::Movie,
                $range,
                (int) config('nntmux.trending.limit', 30),
                (array) $this->userdata->categoryexclusions,
            ),
            'range' => $range,
            'meta_title' => 'Trending Movies - Last '.$range->label(),
            'meta_keywords' => 'trending,movies,popular,downloads,recent',
            'meta_description' => 'The movies most users grabbed in the last '.$range->label(),
        ]);

        return view('movies.trending', $this->viewData);
    }

    /**
     * Update user's movie layout preference
     */
    public function updateLayout(Request $request): mixed
    {
        $request->validate([
            'layout' => 'required|integer|in:1,2',
        ]);

        $user = auth()->user();
        if ($user) {
            $user->movie_layout = (int) $request->input('layout');
            $user->save();

            return response()->json(['success' => true, 'layout' => $user->movie_layout]);
        }

        return response()->json(['success' => false, 'message' => 'User not authenticated'], 401);
    }
}
