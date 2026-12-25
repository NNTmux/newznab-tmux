#nullable enable
using System;
using System.Collections.Generic;
using System.IO;
using System.Linq;
using System.Net;
using System.Net.Http;
using System.Net.Http.Headers;
using System.Net.Http.Json;
using System.Runtime.CompilerServices;
using System.Text.Json;
using System.Threading;
using System.Threading.Tasks;

// .NET 8 or later. Set NNTMUX_URL to the site root and NNTMUX_TOKEN to your API token.
// Run with "dotnet run" for a single recent page, or pass a search path and query.
// Example: dotnet run -- "movies?tmdbid=157336&include=media"
// Download one item with: dotnet run -- download GUID output.nzb
var site = Environment.GetEnvironmentVariable("NNTMUX_URL") ?? throw new Exception("Set NNTMUX_URL");
var token = Environment.GetEnvironmentVariable("NNTMUX_TOKEN") ?? throw new Exception("Set NNTMUX_TOKEN");
using var http = new HttpClient(new HttpClientHandler { AllowAutoRedirect = false }) {
    BaseAddress = new Uri(site.TrimEnd('/') + "/api/v2/"),
    Timeout = TimeSpan.FromSeconds(30)
};
http.DefaultRequestHeaders.Authorization = new AuthenticationHeaderValue("Bearer", token);
using var timeout = new CancellationTokenSource(TimeSpan.FromMinutes(2));
var ct = timeout.Token;
var client = new NNTmuxClient(http);
var caps = await client.GetAsync<Capabilities>("capabilities", ct);
Console.WriteLine(string.Join(", ", caps.Endpoints.Keys));
if (args.Length == 3 && args[0] == "download") {
    await client.DownloadAsync(args[1], args[2], ct);
    return;
}

// Prowlarr: search?cat=2000,5000&minage=1&maxsize=8589934592
// Sonarr:   tv?tvdbid=121361&season=2&episode=3
// Radarr:   movies?tmdbid=157336&year=2014
// Lidarr:   audio?artist=Pink%20Floyd&album=The%20Wall
// Readarr:  books?author=Isaac%20Asimov&title=Foundation
var seen = new HashSet<string>();
await foreach (var page in client.PagesAsync(args.FirstOrDefault() ?? "search?limit=100", ct)) {
    foreach (var item in page.Results) {
        if (seen.Add(item.Guid))
            Console.WriteLine($"{item.Guid} {item.Title} {item.SizeBytes} {item.PublishedAt:O}");
    }
    // For ongoing sync, persist GUIDs and stop at the previously imported page.
    if (args.Length == 0 || page.Usage.Requests.Remaining == 0) break;
}

public sealed class NNTmuxClient(HttpClient http)
{
    static readonly JsonSerializerOptions Json = new(JsonSerializerDefaults.Web) {
        PropertyNamingPolicy = JsonNamingPolicy.CamelCase
    };

    async Task<HttpResponseMessage> SendAsync(string path, CancellationToken ct, bool retry = true)
    {
        var root = http.BaseAddress ?? throw new InvalidOperationException();
        var uri = new Uri(root, path);
        if (!root.IsBaseOf(uri)) throw new ArgumentException("Expected a local API path");
        for (var attempt = 0; ; attempt++) {
            var response = await http.GetAsync(uri, HttpCompletionOption.ResponseHeadersRead, ct);
            if (response.IsSuccessStatusCode) return response;
            using (response) {
                if (response.StatusCode is HttpStatusCode.Unauthorized or HttpStatusCode.Forbidden)
                    throw new UnauthorizedAccessException("Check the API token and account status");
                var delay = response.Headers.RetryAfter?.Delta;
                if (retry && attempt < 2 && (int)response.StatusCode is 429 or 503 &&
                    delay is { TotalSeconds: > 0 and <= 30 }) {
                    await Task.Delay(delay.Value, ct);
                    continue;
                }
                if (response.Content.Headers.ContentType?.MediaType == "application/json") {
                    var error = await response.Content.ReadFromJsonAsync<ApiError>(Json, ct);
                    throw new HttpRequestException($"{error?.Code}: {error?.Error}", null, response.StatusCode);
                }
                response.EnsureSuccessStatusCode();
            }
        }
    }

    public async Task<T> GetAsync<T>(string path, CancellationToken ct)
    {
        using var response = await SendAsync(path, ct);
        return await response.Content.ReadFromJsonAsync<T>(Json, ct) ?? throw new JsonException();
    }

    // Pass filters without offset or cursor. Keep them unchanged between pages.
    public async IAsyncEnumerable<Page> PagesAsync(string path,
        [EnumeratorCancellation] CancellationToken ct = default)
    {
        var prefix = path + (path.Contains('?') ? "&" : "?") + "cursor=";
        string? cursor = "";
        do {
            var page = await GetAsync<Page>(prefix + Uri.EscapeDataString(cursor), ct);
            yield return page;
            cursor = page.Pagination.NextCursor;
        } while (!string.IsNullOrEmpty(cursor));
    }

    public async Task DownloadAsync(string guid, string destination, CancellationToken ct)
    {
        using var response = await SendAsync("getnzb?id=" + Uri.EscapeDataString(guid), ct, retry: false);
        if (response.Content.Headers.ContentType?.MediaType != "application/x-nzb")
            throw new InvalidDataException("Expected an NZB stream");
        await using var file = new FileStream(destination, FileMode.CreateNew, FileAccess.Write);
        await response.Content.CopyToAsync(file, ct);
    }
}

public record Capabilities(Dictionary<string, Endpoint> Endpoints);
public record Endpoint(string Path, string[] Methods, string[] Filters, bool AuthenticationRequired);
public record Page(Pagination Pagination, Usage Usage, List<Release> Results);
public record Pagination(long Total, long Offset, int Limit, int Returned, bool HasMore,
    long? NextOffset, string? NextCursor);
public record Usage(Allowance Requests, Allowance Downloads);
public record Allowance(long Used, long Limit, long Remaining);
public record Release(string Guid, string Title, string MediaType, string? Group, long? SizeBytes,
    DateTimeOffset? PublishedAt, DateTimeOffset? IndexedAt, Categories Categories,
    Identifiers Identifiers, Links Links, Episode? Tv, Movie? Movie, Music? Music, Book? Book,
    Availability? Availability, Artwork? Artwork, Anime? Anime, int[]? CategoryIds);
public record Categories(int ParentId, string? ParentName, int Id, string? Name,
    Subcategory[]? Subcategories);
public record Subcategory(int Id, string? Name);
public record Identifiers(string? Imdb, long? Tmdb, long? Trakt, long? Tvdb, long? Tvmaze,
    long? Tvrage, long? Anidb);
public record Links(Uri Details, Uri Download, Uri Web);
public record Episode(int? Season, [property: System.Text.Json.Serialization.JsonPropertyName("episode")]
    int? Number, string? EpisodeTitle, DateOnly? AirDate);
public record Movie(string? Title, int? Year);
public record Music(string? Artist, string? Album, int? Year);
public record Book(string? Author, string? Title);
public record Anime(long? Anidb, long? Anilist);
public record Availability(bool? Nfo, bool? Preview, bool? Password);
public record Artwork(Uri? Cover);
public record ApiError(string Code, string Error, int Status, bool Retryable, int? RetryAfter);
