import 'package:flutter_test/flutter_test.dart';
import 'package:micay_app/features/cart/domain/cart_models.dart';
import 'package:micay_app/features/cart/presentation/cart_group_panel.dart';

void main() {
  test(
    'combo groups all matching cart rows and leaves unrelated food selectable',
    () {
      final cart = Cart.fromJson({
        'id': 1,
        'version': 1,
        'items': [
          for (final (id, menuId) in [(1, 10), (2, 10), (3, 20), (4, 30)])
            {
              'id': id,
              'menu_item_id': menuId,
              'menu_item': {'id': menuId, 'name': 'Món $menuId'},
              'quantity': 1,
              'unit_price': 20000,
              'topping_price': 0,
              'subtotal': 20000,
            },
        ],
        'combo_lines': [
          {
            'suggestion_id': 5,
            'title': 'Combo mì và nước',
            'menu_item_id': 10,
            'suggested_item_id': 20,
            'quantity': 1,
            'combo_price': 35000,
            'saving': 5000,
          },
        ],
      });

      final groups = cartGroups(cart);
      expect(groups.length, 2);
      expect(groups.first.combo?.comboPrice, 35000);
      expect(groups.first.items.map((item) => item.id).toSet(), {1, 2, 3});
      expect(groups.last.items.single.id, 4);
    },
  );
}
