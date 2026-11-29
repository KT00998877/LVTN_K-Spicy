import 'package:dio/dio.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:micay_app/core/api/dio_client.dart';
import 'package:micay_app/features/menu/presentation/favorites_screen.dart';
import 'package:micay_app/features/news/presentation/promotion_news_screen.dart';

void main() {
  test('favorites load and can be removed through the matching API', () async {
    final requests = <RequestOptions>[];
    final dio = Dio()
      ..interceptors.add(InterceptorsWrapper(onRequest: (request, handler) {
        requests.add(request);
        handler.resolve(Response(requestOptions: request, data: request.method == 'GET'
            ? {'data': [{'id': 7, 'name': 'Mì cay', 'slug': 'mi-cay', 'price': 85000, 'image_url': ''}]}
            : {'success': true}));
      }));
    addTearDown(dio.close);
    final container = ProviderContainer(overrides: [dioProvider.overrideWithValue(dio)]);
    addTearDown(container.dispose);

    final items = await container.read(favoriteItemsProvider.future);
    expect(items.single.name, 'Mì cay');
    await setFavorite(dio, items.single.id, favorite: false);
    expect(requests.map((request) => '${request.method} ${request.path}'),
        ['GET /favorites', 'DELETE /favorites/7']);
  });

  test('promotion blog loads a page and its article', () async {
    final requests = <RequestOptions>[];
    final dio = Dio()
      ..interceptors.add(InterceptorsWrapper(onRequest: (request, handler) {
        requests.add(request);
        handler.resolve(Response(requestOptions: request, data: request.path == '/news'
            ? {'data': [{'slug': 'uu-dai-moi', 'title': 'Ưu đãi mới'}], 'last_page': 3}
            : {'data': {'slug': 'uu-dai-moi', 'title': 'Ưu đãi mới', 'content': '<p>Nội dung</p>'}}));
      }));
    addTearDown(dio.close);
    final container = ProviderContainer(overrides: [dioProvider.overrideWithValue(dio)]);
    addTearDown(container.dispose);

    final page = await container.read(promotionPostsPageProvider(2).future);
    final article = await container.read(promotionPostProvider('uu-dai-moi').future);
    expect(page.items.single.slug, 'uu-dai-moi');
    expect(page.lastPage, 3);
    expect(article.content, '<p>Nội dung</p>');
    expect(requests.first.queryParameters, {'section': 'PROMOTION', 'page': 2});
    expect(requests.last.path, '/news/uu-dai-moi');
  });
}
