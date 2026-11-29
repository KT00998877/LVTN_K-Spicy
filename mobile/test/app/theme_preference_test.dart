import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:micay_app/app/theme.dart';
import 'package:micay_app/app/theme_preference.dart';
import 'package:shared_preferences/shared_preferences.dart';

void main() {
  testWidgets('theme choice updates app and survives reload', (tester) async {
    SharedPreferences.setMockInitialValues({});
    final prefs = await SharedPreferences.getInstance();
    final container = ProviderContainer(overrides: [
      themePreferenceProvider.overrideWith((_) => ThemePreference(prefs, savedThemeMode(prefs))),
    ]);
    addTearDown(container.dispose);
    await tester.pumpWidget(UncontrolledProviderScope(
      container: container,
      child: Consumer(builder: (context, ref, _) => MaterialApp(
        theme: AppTheme.light(), darkTheme: AppTheme.dark(),
        themeMode: ref.watch(themePreferenceProvider),
        home: const Scaffold(body: ThemeChoiceButton()),
      )),
    ));
    await tester.tap(find.byTooltip('Chọn giao diện'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Tối'));
    await tester.pumpAndSettle();
    expect(container.read(themePreferenceProvider), ThemeMode.dark);
    expect(savedThemeMode(prefs), ThemeMode.dark);
    expect(AppTheme.dark().brightness, Brightness.dark);
    expect(AppTheme.light().brightness, Brightness.light);
  });

  testWidgets('login controls survive repeated light and dark switches', (tester) async {
    final theme = ValueNotifier<ThemeMode>(ThemeMode.light);
    addTearDown(theme.dispose);
    await tester.pumpWidget(ValueListenableBuilder<ThemeMode>(
      valueListenable: theme,
      builder: (_, mode, __) => MaterialApp(
        theme: AppTheme.light(),
        darkTheme: AppTheme.dark(),
        themeMode: mode,
        home: Scaffold(body: Column(children: [
          const TextField(decoration: InputDecoration(labelText: 'Mật khẩu')),
          TextButton(onPressed: () {}, child: const Text('Đăng ký')),
          ElevatedButton(onPressed: () {}, child: const Text('Đăng nhập')),
        ])),
      ),
    ));
    for (final mode in [ThemeMode.dark, ThemeMode.light, ThemeMode.dark]) {
      theme.value = mode;
      await tester.pumpAndSettle();
      expect(tester.takeException(), isNull);
    }
  });
}
