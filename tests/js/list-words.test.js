import {expect, it} from 'vitest';
import {joinedList} from 'app/list-words';

it.each([
    [[], ''],
    [['a'], 'a'],
    [['a', 'b'], 'a and b'],
    [['a', 'b', 'c'], 'a, b, and c'],
    [[1, 2, 3, 4], '1, 2, 3, and 4'],
])('joins %j for a sentence', (items, text) => {
    expect(joinedList(items)).toBe(text);
});
