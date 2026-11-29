import { useCallback, useEffect, useMemo, useState } from 'react';

/**
 * Page through an array that came back in a single API response. This keeps
 * every data-backed screen on a consistent 10-record page size while the
 * server-paginated screens continue to use `usePaginatedResource`.
 */
export function useLocalPagination<T>(items: T[], perPage = 10) {
  const [limit, setLimit] = useState(perPage);

  useEffect(() => {
    setLimit(perPage);
  }, [items.length, perPage]);

  const visibleItems = useMemo(() => items.slice(0, limit), [items, limit]);
  const hasMore = visibleItems.length < items.length;
  const loadMore = useCallback(() => {
    setLimit((current) => Math.min(current + perPage, items.length));
  }, [items.length, perPage]);

  return {
    items: visibleItems,
    hasMore,
    loadMore,
  };
}
