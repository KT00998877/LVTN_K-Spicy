import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:shared_preferences/shared_preferences.dart';

const _key = 'kspicy_theme';

ThemeMode savedThemeMode(SharedPreferences prefs) {
  return switch (prefs.getString(_key)) {
    'light' => ThemeMode.light,
    'dark' => ThemeMode.dark,
    _ => ThemeMode.system,
  };
}

class ThemePreference extends StateNotifier<ThemeMode> {
  ThemePreference(this._prefs, ThemeMode initial) : super(initial);

  final SharedPreferences? _prefs;

  Future<void> setMode(ThemeMode mode) async {
    state = mode;
    await _prefs?.setString(_key, mode.name);
  }
}

final themePreferenceProvider = StateNotifierProvider<ThemePreference, ThemeMode>(
  (_) => ThemePreference(null, ThemeMode.system),
);

class ThemeChoiceButton extends ConsumerWidget {
  const ThemeChoiceButton({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final current = ref.watch(themePreferenceProvider);
    final dark = current == ThemeMode.dark ||
        (current == ThemeMode.system && MediaQuery.platformBrightnessOf(context) == Brightness.dark);
    return PopupMenuButton<ThemeMode>(
      tooltip: 'Chọn giao diện',
      icon: Icon(dark ? Icons.dark_mode_outlined : Icons.light_mode_outlined),
      onSelected: (mode) => ref.read(themePreferenceProvider.notifier).setMode(mode),
      itemBuilder: (_) => [
        for (final (mode, label, icon) in [
          (ThemeMode.system, 'Theo hệ thống', Icons.settings_brightness_rounded),
          (ThemeMode.light, 'Sáng', Icons.light_mode_outlined),
          (ThemeMode.dark, 'Tối', Icons.dark_mode_outlined),
        ])
          PopupMenuItem<ThemeMode>(
            value: mode,
            child: Row(children: [
              Icon(icon, size: 20),
              const SizedBox(width: 12),
              Expanded(child: Text(label)),
              if (current == mode) const Icon(Icons.check_rounded, size: 20),
            ]),
          ),
      ],
    );
  }
}
